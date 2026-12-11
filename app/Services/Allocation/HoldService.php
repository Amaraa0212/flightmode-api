<?php

namespace App\Services\Allocation;

use App\Enums\ActivityChannel;
use App\Enums\CabinClass;
use App\Exceptions\BusinessRuleException;
use App\Models\AgencyAllocation;
use App\Models\AgencyHold;
use App\Models\Fare;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Fare\FareQuoteService;
use Illuminate\Support\Facades\DB;

/**
 * Agency holds: seats of the agency's own allocation kept now, names entered later (BookingService with `hold_id`).
 * Held seats without a name count as taken for everyone else selling on the allocation until the names deadline.
 */
class HoldService
{
    public function __construct(
        private readonly AllocationService $allocations,
        private readonly ActivityLogger $logger,
        private readonly FareQuoteService $quotes,
    ) {}

    public function create(AgencyAllocation $allocation, CabinClass $cabin, int $seats, ?int $bucketId, User $actor, ActivityChannel $channel, ?int $fareId = null): AgencyHold
    {
        return DB::transaction(function () use ($allocation, $cabin, $seats, $bucketId, $actor, $channel, $fareId) {
            $allocation = AgencyAllocation::query()->with(['cabins', 'fares', 'outboundFlight', 'returnFlight'])->lockForUpdate()->findOrFail($allocation->id);

            if ($actor->isAgencyUser()) {
                $allocation->assertAgencyActive();
            }
            if (! $allocation->isOpenForNames()) {
                throw BusinessRuleException::make('names_deadline_passed', $allocation->namesClosedMessage());
            }

            // a pool cabin row may have 0 seats (sells without a limit of its own)
            $cabinRow = $allocation->cabins->firstWhere('cabin_class', $cabin);
            if (! $cabinRow || (! $allocation->isPool() && $cabinRow->seats < 1)) {
                throw BusinessRuleException::make('cabin_not_in_allocation', "This allocation has no seats in cabin {$cabin->value}.");
            }

            $bucket = $bucketId ? $allocation->fares->firstWhere('id', $bucketId) : null;
            if ($bucketId && ! $bucket) {
                throw BusinessRuleException::make('fare_not_in_allocation', 'The chosen fare does not belong to this allocation.');
            }
            if ($allocation->uses_fare_quotas && ! $bucket) {
                throw BusinessRuleException::make('fare_required', 'Choose a fare for this allocation.');
            }
            if ($bucket && $bucket->cabin_class !== $cabin) {
                throw BusinessRuleException::make('fare_wrong_cabin', 'The chosen fare is for another cabin.');
            }

            // published fares: the hold keeps a bookable fare base, within its booking class seats on a pool
            $published = null;
            if ($allocation->uses_published_fares) {
                $published = $fareId ? Fare::query()->with('fareClass.rbd')->find($fareId) : null;
                if (! $published) {
                    throw BusinessRuleException::make('fare_required', 'Choose a fare for this allocation.');
                }
                $this->quotes->assertBookable($published, $allocation->outboundFlight, $allocation->returnFlight, $cabin);
                $left = $allocation->isPool() ? $this->quotes->available($published, $allocation->outboundFlight, $allocation->returnFlight) : null;
                if ($left !== null && $seats > $left) {
                    throw BusinessRuleException::make('rbd_sold_out', "Booking class {$published->fareClass->rbd->code}: only {$left} seat(s) left.");
                }
            }

            // pool: also what is left on the flight — a seat held here is gone for the other agencies
            $free = $this->allocations->freeToTake($allocation, $cabin, $bucket);
            if ($seats > $free) {
                throw BusinessRuleException::make('not_enough_seats', 'Only '.max(0, $free).' seat(s) left to hold.');
            }

            $hold = AgencyHold::create([
                'airline_id' => $allocation->airline_id,
                'agency_id' => $allocation->agency_id,
                'agency_allocation_id' => $allocation->id,
                'agency_allocation_fare_id' => $bucket?->id,
                'fare_id' => $published?->id,
                'cabin_class' => $cabin,
                'seats' => $seats,
                'created_by' => $actor->id,
            ]);

            $this->logger->log($channel, 'hold.created', "{$seats} seat(s) {$cabin->value}", $hold, $allocation->outbound_flight_id);

            return $hold;
        });
    }

    /** Frees the seats that have no name yet; named passengers stay booked. */
    public function release(AgencyHold $hold, ActivityChannel $channel): AgencyHold
    {
        if (! $hold->isActive()) {
            throw BusinessRuleException::make('hold_released', 'This hold is already released.');
        }

        $hold->update(['status' => AgencyHold::RELEASED, 'released_at' => now()]);
        $this->logger->log($channel, 'hold.released', null, $hold, $hold->allocation?->outbound_flight_id);

        return $hold;
    }

    /** @return array{seats: int, named: int, remaining: int, is_open_for_names: bool} */
    public function usage(AgencyHold $hold): array
    {
        $named = $this->allocations->namedOnHold($hold);
        $open = $hold->isActive() && $hold->allocation->isOpenForNames();

        return [
            'seats' => $hold->seats,
            'named' => $named,
            'remaining' => $open ? max(0, $hold->seats - $named) : 0,
            'is_open_for_names' => $open,
        ];
    }
}
