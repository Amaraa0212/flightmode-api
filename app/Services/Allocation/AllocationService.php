<?php

namespace App\Services\Allocation;

use App\Enums\CabinClass;
use App\Enums\PassengerType;
use App\Enums\SegmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Agency;
use App\Models\AgencyAllocation;
use App\Models\AgencyAllocationCabin;
use App\Models\AgencyAllocationFare;
use App\Models\AgencyHold;
use App\Models\Flight;
use App\Models\PassengerSegment;
use App\Services\Integrations\Chinggis\ChinggisSync;
use Illuminate\Support\Facades\DB;

/**
 * Agency seat allocations: creation with quota checks, usage and availability.
 * "Used" always means: non-infant passengers of this allocation that hold a place on the outbound flight.
 *
 * A fixed allocation takes its seats out of the flight. A pool allocation takes nothing out: the pool agencies sell
 * the flight's free seats together (what they sell counts like a direct sale), each up to its optional limit, and
 * the unnamed seats of a pool agency's hold are gone for everyone else.
 */
class AllocationService
{
    public function __construct(private readonly ChinggisSync $chinggis) {}

    /**
     * @param array{airline_id: int, agency_id: int, outbound_flight_id: int, return_flight_id?: ?int, mode?: string, seats: int, deadline: string,
     *              is_waitlist?: bool, uses_published_fares?: bool, cabins: array<string, int>, fares?: array<int, array<string, mixed>>} $data
     */
    public function save(array $data, ?AgencyAllocation $allocation = null): AgencyAllocation
    {
        return DB::transaction(function () use ($data, $allocation) {
            $outbound = Flight::query()->lockForUpdate()->findOrFail($data['outbound_flight_id']);
            $return = isset($data['return_flight_id']) ? Flight::query()->lockForUpdate()->findOrFail($data['return_flight_id']) : null;

            foreach (array_filter([$outbound, $return]) as $flight) {
                if ((int) $flight->airline_id !== (int) $data['airline_id']) {
                    throw BusinessRuleException::make('flight_other_airline', "Flight {$flight->flight_number} belongs to another airline.");
                }
            }

            if ($return && $return->scheduled_departure_at->lt($outbound->scheduled_departure_at)) {
                throw BusinessRuleException::make('return_before_outbound', 'The return flight departs before the outbound flight.');
            }

            // an agency made inactive keeps the allocation it has: it can be changed or lowered, not given more seats
            $keeps = $allocation?->exists && (int) $allocation->agency_id === (int) $data['agency_id']
                && (int) $data['seats'] <= (int) $allocation->seats
                && ($data['mode'] ?? $allocation->mode) === $allocation->mode;
            if (! $keeps) {
                $this->assertAgencyContracted($data['agency_id'], $data['airline_id']);
            }
            $this->assertNotDuplicate($data, $allocation);

            $mode = $data['mode'] ?? $allocation?->mode ?? AgencyAllocation::FIXED;
            $pool = $mode === AgencyAllocation::POOL;

            if ($pool) {
                // nothing is taken out of the flight: the cabins are what the agency may sell, their seats a limit (0 = none)
                $data['cabins'] = ($data['cabins'] ?? []) ?: $outbound->aircraft?->cabins()->where('seat_count', '>', 0)
                    ->pluck('cabin_class')->mapWithKeys(fn ($c) => [$c->value => 0])->all() ?? [];
                if ($data['cabins'] === []) {
                    throw BusinessRuleException::make('cabin_required', 'Choose at least one cabin the agency may sell.');
                }
                if ($data['seats'] > 0 && max($data['cabins']) > $data['seats']) {
                    throw BusinessRuleException::make('cabins_exceed_seats', 'A cabin limit is higher than the allocation limit.');
                }
            } else {
                // the names deadline moved later: the unsold seats taken back at the old deadline go back to the agency
                $restore = $allocation?->released_at && $this->reopensNames($allocation, $data)
                    && Agency::sellsFor((int) $data['agency_id'], (int) $data['airline_id']);
                if ($restore) {
                    $data = $this->withReleasedSeats($allocation, $data, array_filter([$outbound, $return]));
                }

                if ($data['seats'] < 1) {
                    throw BusinessRuleException::make('seats_required', 'A fixed allocation needs at least one seat.');
                }

                foreach (array_filter([$outbound, $return]) as $flight) {
                    $free = $this->seatsLeftForAllocations($flight, $allocation);
                    if ($data['seats'] > $free) {
                        throw BusinessRuleException::make('not_enough_seats',
                            "Flight {$flight->flight_number} has only {$free} seat(s) left for allocations.");
                    }
                }

                foreach (array_filter([$outbound, $return]) as $flight) {
                    foreach ($data['cabins'] as $cabin => $seats) {
                        if ($seats <= 0) {
                            continue;
                        }
                        $cabinClass = CabinClass::from($cabin);
                        $free = $this->cabinSeatsLeftForAllocations($flight, $cabinClass, $allocation);
                        if ($seats > $free) {
                            throw BusinessRuleException::make('not_enough_cabin_seats',
                                "Flight {$flight->flight_number}: cabin {$cabinClass->value} has only {$free} seat(s) left for allocations.");
                        }
                    }
                }

                if (array_sum($data['cabins']) > $data['seats']) {
                    throw BusinessRuleException::make('cabins_exceed_seats', 'Cabin seats add up to more than the allocation.');
                }
            }

            if ($allocation && ($data['seats'] > 0 || ! $pool) && $data['seats'] < $this->usedSeats($allocation)) {
                throw BusinessRuleException::make('below_used', 'Seats cannot be lower than the passengers already booked.');
            }

            $published = (bool) ($data['uses_published_fares'] ?? $allocation?->uses_published_fares ?? false);
            if ($published) {
                // published fares replace the fare buckets
                $data['fares'] = [];
            }

            // an update without "fares" keeps the fare buckets it has
            $syncFares = array_key_exists('fares', $data) || ! $allocation?->exists;

            $allocation ??= new AgencyAllocation(['created_by' => auth()->id()]);
            $allocation->fill([
                'airline_id' => $data['airline_id'],
                'agency_id' => $data['agency_id'],
                'outbound_flight_id' => $outbound->id,
                'return_flight_id' => $return?->id,
                'mode' => $mode,
                'seats' => $data['seats'],
                'deadline' => $data['deadline'],
                'deadline_hours' => array_key_exists('deadline_hours', $data) ? $data['deadline_hours'] : $allocation?->deadline_hours,
                'is_waitlist' => $data['is_waitlist'] ?? false,
                'uses_published_fares' => $published,
            ])->fill(! empty($restore) ? ['released_at' => null, 'released_seats' => null, 'released_cabins' => null] : [])
                ->fill($syncFares ? ['uses_fare_quotas' => ! empty($data['fares'])] : [])->save();

            $allocation->cabins()->delete();
            foreach ($data['cabins'] as $cabin => $seats) {
                // a pool cabin row with 0 seats = may sell this cabin without a limit
                if ($seats > 0 || $pool) {
                    $allocation->cabins()->create(['cabin_class' => CabinClass::from($cabin), 'seats' => $seats]);
                }
            }

            if ($syncFares) {
                $this->syncFares($allocation, $data['fares'] ?? []);
            }

            $allocation->load(['cabins', 'fares.fare', 'outboundFlight', 'returnFlight', 'agency']);
            $this->chinggis->pushAllocation($allocation);

            return $allocation;
        });
    }

    public function delete(AgencyAllocation $allocation): void
    {
        if ($allocation->bookings()->whereHas('passengers')->exists()) {
            throw BusinessRuleException::make('allocation_has_bookings', 'Cannot delete an allocation that has passengers.');
        }

        $this->chinggis->cancelAllocation($allocation);
        $allocation->delete();
    }

    /**
     * Fixed allocations whose names deadline has passed give their unsold seats back to the flight: the cabins and the
     * total shrink to what is sold, so the pool agencies and direct sales can sell the rest. Returns the allocations released.
     */
    public function releaseUnsold(): int
    {
        $due = AgencyAllocation::query()
            ->where('mode', AgencyAllocation::FIXED)
            ->whereNull('released_at')
            ->whereHas('outboundFlight', fn ($q) => $q->where('scheduled_departure_at', '>', now())
                ->whereNotIn('status', ['departed', 'cancelled']))
            ->with(['outboundFlight', 'cabins'])
            ->get()
            ->filter(fn (AgencyAllocation $a) => ! $a->isOpenForNames());

        foreach ($due as $allocation) {
            DB::transaction(function () use ($allocation) {
                $allocation = AgencyAllocation::query()->with(['outboundFlight', 'cabins'])->lockForUpdate()->findOrFail($allocation->id);
                if ($allocation->released_at) {
                    return;
                }

                $before = $allocation->seats;
                $releasedCabins = [];
                foreach ($allocation->cabins as $cabin) {
                    $keep = min($cabin->seats, $this->usedSeats($allocation, $cabin->cabin_class));
                    if ($cabin->seats > $keep) {
                        $releasedCabins[$cabin->cabin_class->value] = $cabin->seats - $keep;
                    }
                    $cabin->update(['seats' => $keep]);
                }
                $kept = min($before, $this->usedSeats($allocation));
                $allocation->forceFill([
                    'seats' => $kept,
                    'released_at' => now(),
                    'released_seats' => $before - $kept,
                    'released_cabins' => $releasedCabins ?: null,
                ])->save();

                if ($before > $kept) {
                    $this->chinggis->pushAllocation($allocation->load(['cabins', 'fares.fare', 'outboundFlight', 'returnFlight', 'agency']));
                }
            });
        }

        return $due->count();
    }

    /** Whether the deadline being saved opens a closed (released) allocation for names again. */
    private function reopensNames(AgencyAllocation $allocation, array $data): bool
    {
        $probe = (clone $allocation)->forceFill([
            'deadline' => $data['deadline'],
            'deadline_hours' => array_key_exists('deadline_hours', $data) ? $data['deadline_hours'] : $allocation->deadline_hours,
        ]);
        $probe->setRelation('outboundFlight', $allocation->outboundFlight()->first());

        return $probe->isOpenForNames();
    }

    /**
     * Adds the unsold seats a released fixed allocation gave back at its names deadline to the seats being saved, as
     * far as the flights still have room for them (seats sold or given to others since then are not taken away).
     *
     * @param  list<Flight>  $flights
     */
    private function withReleasedSeats(AgencyAllocation $allocation, array $data, array $flights): array
    {
        $perCabin = (array) ($allocation->released_cabins ?? []);
        if ($perCabin === [] && $allocation->released_seats) {
            // released before the per-cabin split was kept: back to the allocation's biggest cabin, else economy
            $cabin = $allocation->cabins()->orderByDesc('seats')->first()?->cabin_class->value ?? CabinClass::Economy->value;
            $perCabin = [$cabin => (int) $allocation->released_seats];
        }

        $cabins = array_map('intval', (array) ($data['cabins'] ?? []));
        // room on every flight beyond the seats being saved
        $totalRoom = min(array_map(fn (Flight $f) => $this->seatsLeftForAllocations($f, $allocation), $flights)) - (int) $data['seats'];
        $restored = 0;
        foreach ($perCabin as $cabin => $seats) {
            $cabinClass = CabinClass::from($cabin);
            $cabinRoom = min(array_map(fn (Flight $f) => $this->cabinSeatsLeftForAllocations($f, $cabinClass, $allocation), $flights))
                - ($cabins[$cabin] ?? 0);
            $give = max(0, min((int) $seats, $cabinRoom, $totalRoom - $restored));
            if ($give > 0) {
                $cabins[$cabin] = ($cabins[$cabin] ?? 0) + $give;
                $restored += $give;
            }
        }

        return ['cabins' => $cabins, 'seats' => (int) $data['seats'] + $restored] + $data;
    }

    /** Seats of a flight not yet given to fixed allocations, sold outside them (direct / pool) or held by pool agencies. */
    public function seatsLeftForAllocations(Flight $flight, ?AgencyAllocation $except = null): int
    {
        $total = (int) $flight->aircraft?->total_seats;

        $allocated = AgencyAllocation::query()
            ->where('mode', AgencyAllocation::FIXED)
            ->where(fn ($q) => $q->where('outbound_flight_id', $flight->id)->orWhere('return_flight_id', $flight->id))
            ->when($except?->exists, fn ($q) => $q->whereKeyNot($except->id))
            ->sum('seats');

        $sold = $this->soldOutsideFixed($flight)->count();

        return max(0, $total - (int) $allocated - $sold - $this->poolHeldSeats($flight));
    }

    /**
     * Seats of one cabin not yet given to allocations or sold directly by the airline. The cabin size is the
     * flight's seat inventory (seats + oversell - curtail) when it has one, otherwise the aircraft cabin.
     */
    public function cabinSeatsLeftForAllocations(Flight $flight, CabinClass $cabin, ?AgencyAllocation $except = null): int
    {
        return max(0, $this->cabinAllocationRoom($flight, $cabin, $except));
    }

    /**
     * Same as cabinSeatsLeftForAllocations, but negative when the cabin is already over-allocated. This is also what
     * pool agencies may still sell: `$exceptPassengerId` / `$exceptHoldId` leave out the passenger being changed and
     * the hold being named.
     */
    public function cabinAllocationRoom(Flight $flight, CabinClass $cabin, ?AgencyAllocation $except = null, ?int $exceptPassengerId = null, ?int $exceptHoldId = null): int
    {
        $inventory = $flight->cabinInventory()->get();
        $size = $inventory->isNotEmpty()
            ? (int) $inventory->first(fn ($c) => $c->cabin_class === $cabin)?->capacity()
            : (int) $flight->aircraft?->cabins()->where('cabin_class', $cabin->value)->value('seat_count');

        $allocated = AgencyAllocationCabin::query()
            ->where('cabin_class', $cabin->value)
            ->whereHas('allocation', fn ($q) => $q
                ->where('mode', AgencyAllocation::FIXED)
                ->where(fn ($x) => $x->where('outbound_flight_id', $flight->id)->orWhere('return_flight_id', $flight->id))
                ->when($except?->exists, fn ($x) => $x->whereKeyNot($except->id)))
            ->sum('seats');

        $sold = $this->soldOutsideFixed($flight)
            ->where('cabin_class', $cabin->value)
            ->when($exceptPassengerId, fn ($q) => $q->where('passenger_id', '!=', $exceptPassengerId))
            ->count();

        return $size - (int) $allocated - $sold - $this->poolHeldSeats($flight, $cabin, $exceptHoldId);
    }

    /** Seats a pool allocation may still sell in a cabin: the shared room on each of its flights. */
    public function poolRoom(AgencyAllocation $allocation, CabinClass $cabin, ?int $exceptPassengerId = null, ?int $exceptHoldId = null): int
    {
        $allocation->loadMissing(['outboundFlight', 'returnFlight']);

        return max(0, min(array_map(
            fn (Flight $flight) => $this->cabinAllocationRoom($flight, $cabin, null, $exceptPassengerId, $exceptHoldId),
            array_filter([$allocation->outboundFlight, $allocation->returnFlight]),
        )));
    }

    /**
     * Seats the allocation can still take in a cabin (fare bucket, when given): its own limits and, for a pool,
     * what is left on the flight. Holds and names use this.
     */
    public function freeToTake(AgencyAllocation $allocation, CabinClass $cabin, ?AgencyAllocationFare $bucket = null, ?int $exceptPassengerId = null, ?AgencyHold $hold = null): int
    {
        $allocation->loadMissing('cabins');
        $row = $allocation->cabins->firstWhere('cabin_class', $cabin);
        if (! $row) {
            return 0;
        }

        $taken = fn (?CabinClass $c = null) => $this->usedSeats($allocation, $c, $exceptPassengerId) + $this->heldSeats($allocation, $c, null, $hold?->id);
        $limits = [];
        // a pool cabin / allocation with 0 seats has no limit of its own
        if (! $allocation->isPool() || $row->seats > 0) {
            $limits[] = $row->seats - $taken($cabin);
        }
        if (! $allocation->isPool() || $allocation->seats > 0) {
            $limits[] = $allocation->seats - $taken();
        }
        if ($bucket && $bucket->seats > 0) {
            $limits[] = $bucket->seats - $this->usedFareSeats($bucket, $exceptPassengerId) - $this->heldSeats($allocation, null, $bucket, $hold?->id);
        }
        if ($allocation->isPool()) {
            $limits[] = $this->poolRoom($allocation, $cabin, $exceptPassengerId, $hold?->id);
        }

        return max(0, min($limits));
    }

    public function usedSeats(AgencyAllocation $allocation, ?CabinClass $cabin = null, ?int $exceptPassengerId = null): int
    {
        // coupons sold from this quota (a round trip's return coupon counts on its return quota)
        return $this->activeAdultSegments()
            ->where('flight_id', $allocation->outbound_flight_id)
            ->where('agency_allocation_id', $allocation->id)
            ->when($cabin, fn ($q) => $q->where('cabin_class', $cabin->value))
            ->when($exceptPassengerId, fn ($q) => $q->where('passenger_id', '!=', $exceptPassengerId))
            ->count();
    }

    public function usedFareSeats(AgencyAllocationFare $bucket, ?int $exceptPassengerId = null): int
    {
        $bucket->loadMissing('allocation');

        // a round trip gives the passenger one coupon per flight with the same bucket — count the outbound one only
        return PassengerSegment::query()
            ->where('agency_allocation_fare_id', $bucket->id)
            ->where('flight_id', $bucket->allocation->outbound_flight_id)
            ->whereNotIn('status', [SegmentStatus::Cancelled])
            ->when($exceptPassengerId, fn ($q) => $q->where('passenger_id', '!=', $exceptPassengerId))
            ->whereHas('passenger', fn ($q) => $q->whereNull('infant_of_passenger_id'))
            ->count();
    }

    /**
     * @return array{seats: int, used: int, remaining: int, is_open_for_names: bool, names_deadline_at: string,
     *               cabins: array<int, array<string, mixed>>, fares: array<int, array<string, mixed>>}
     */
    /** Infants the flights of the allocation can still take (the fewest of them); null when the aircraft sets no limit */
    public function infantsLeft(AgencyAllocation $allocation): ?int
    {
        $left = Flight::query()->with('aircraft')->whereIn('id', $allocation->flightIds())->get()
            ->map(function (Flight $flight) {
                $max = $flight->aircraft?->max_infants;
                if (! $max) {
                    return null;
                }
                $infants = PassengerSegment::query()->where('flight_id', $flight->id)
                    ->where('status', '!=', SegmentStatus::Cancelled->value)
                    ->whereHas('passenger', fn ($q) => $q->whereNotNull('infant_of_passenger_id'))->count();

                return max(0, $max - $infants);
            })->filter(fn ($n) => $n !== null);

        return $left->isEmpty() ? null : (int) $left->min();
    }

    public function usage(AgencyAllocation $allocation): array
    {
        $allocation->loadMissing(['cabins', 'fares.fare', 'outboundFlight']);
        $used = $this->usedSeats($allocation);
        $held = $this->heldSeats($allocation);
        $remaining = max(0, $allocation->seats - $used - $held);
        if ($allocation->isPool()) {
            // what the agency can still sell: the shared room, within its own limit
            $room = $allocation->cabins->sum(fn ($cabin) => $this->freeToTake($allocation, $cabin->cabin_class));
            $remaining = $allocation->seats > 0 ? min($remaining, $room) : $room;
        }

        return [
            'mode' => $allocation->mode,
            'seats' => $allocation->seats,
            'used' => $used,
            'held' => $held,
            'remaining' => $remaining,
            // infants on a lap need no seat but the aircraft takes only so many (null: no limit)
            'infants_left' => $this->infantsLeft($allocation),
            'is_open_for_names' => $allocation->isOpenForNames(),
            'checkin_started' => $allocation->isCheckinStarted(),
            'names_closed_message' => $allocation->namesClosedMessage(),
            'names_deadline_at' => $allocation->namesDeadlineAt()->toIso8601String(),
            'cabins' => $allocation->cabins->map(function ($cabin) use ($allocation) {
                $usedInCabin = $this->usedSeats($allocation, $cabin->cabin_class);
                $heldInCabin = $this->heldSeats($allocation, $cabin->cabin_class);

                return [
                    'cabin_class' => $cabin->cabin_class->value,
                    'seats' => $cabin->seats,
                    'used' => $usedInCabin,
                    'held' => $heldInCabin,
                    'remaining' => $allocation->isPool()
                        ? $this->freeToTake($allocation, $cabin->cabin_class)
                        : max(0, $cabin->seats - $usedInCabin - $heldInCabin),
                ];
            })->values()->all(),
            'fares' => $allocation->fares->map(function (AgencyAllocationFare $bucket) use ($allocation) {
                $sold = $this->usedFareSeats($bucket);
                $heldOnFare = $this->heldSeats($allocation, null, $bucket);

                return [
                    'id' => $bucket->id,
                    'fare_id' => $bucket->fare_id,
                    'fare_class' => $bucket->fareClass(),
                    'cabin_class' => $bucket->cabin_class->value,
                    'seats' => $bucket->seats,
                    'sold' => $sold,
                    'held' => $heldOnFare,
                    'remaining' => $bucket->seats > 0 ? max(0, $bucket->seats - $sold - $heldOnFare) : null,
                    'price' => $bucket->priceFor(PassengerType::Adult),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Throws when the cabin / fare bucket of an allocation cannot take one more passenger.
     * Seats kept by other agencies' holds count as taken; a passenger named on `$hold` uses that hold's seats.
     */
    public function assertCanTake(AgencyAllocation $allocation, CabinClass $cabin, ?AgencyAllocationFare $bucket, ?int $exceptPassengerId = null, ?AgencyHold $hold = null): void
    {
        if ($allocation->isPool()) {
            $this->assertPoolCanTake($allocation, $cabin, $exceptPassengerId, $hold);
        } else {
            $this->assertFixedCanTake($allocation, $cabin, $exceptPassengerId, $hold);
        }

        if ($bucket && $bucket->seats > 0
            && $this->usedFareSeats($bucket, $exceptPassengerId) + $this->heldSeats($allocation, null, $bucket, $hold?->id) >= $bucket->seats) {
            throw BusinessRuleException::make('fare_full', "Fare quota is full ({$bucket->seats} seat(s)).");
        }

        if ($hold && $this->namedOnHold($hold, $exceptPassengerId) >= $hold->seats) {
            throw BusinessRuleException::make('hold_full', "Every seat of this hold already has a name ({$hold->seats}).");
        }
    }

    private function assertPoolCanTake(AgencyAllocation $allocation, CabinClass $cabin, ?int $exceptPassengerId, ?AgencyHold $hold): void
    {
        $row = $allocation->cabins->firstWhere('cabin_class', $cabin);
        if (! $row) {
            throw BusinessRuleException::make('cabin_not_in_allocation', "This allocation does not sell cabin {$cabin->value}.");
        }
        if ($row->seats > 0 && $this->usedSeats($allocation, $cabin, $exceptPassengerId) + $this->heldSeats($allocation, $cabin, null, $hold?->id) >= $row->seats) {
            throw $this->quotaFull('cabin_full', $allocation, $row->seats, $cabin);
        }
        if ($allocation->seats > 0 && $this->usedSeats($allocation, null, $exceptPassengerId) + $this->heldSeats($allocation, null, null, $hold?->id) >= $allocation->seats) {
            throw $this->quotaFull('allocation_full', $allocation, $allocation->seats);
        }
        if ($this->poolRoom($allocation, $cabin, $exceptPassengerId, $hold?->id) < 1) {
            throw BusinessRuleException::make('flight_full', "No seat left for sale in cabin {$cabin->value} of this flight.");
        }
    }

    private function assertFixedCanTake(AgencyAllocation $allocation, CabinClass $cabin, ?int $exceptPassengerId, ?AgencyHold $hold): void
    {
        $cabinSeats = (int) $allocation->cabins->firstWhere('cabin_class', $cabin)?->seats;
        $heldInCabin = $this->heldSeats($allocation, $cabin, null, $hold?->id);
        if ($this->usedSeats($allocation, $cabin, $exceptPassengerId) + $heldInCabin >= $cabinSeats) {
            throw $this->quotaFull('cabin_full', $allocation, $cabinSeats, $cabin);
        }

        if ($this->usedSeats($allocation, null, $exceptPassengerId) + $this->heldSeats($allocation, null, null, $hold?->id) >= $allocation->seats) {
            throw $this->quotaFull('allocation_full', $allocation, $allocation->seats);
        }
    }

    /**
     * The agency's own quota is used up (the aircraft may still have seats): says which flight, how many seats were
     * given, and that the airline gives more.
     */
    private function quotaFull(string $code, AgencyAllocation $allocation, int $given, ?CabinClass $cabin = null): BusinessRuleException
    {
        $flight = $allocation->loadMissing('outboundFlight')->outboundFlight?->flight_number;
        $what = $cabin ? "cabin {$cabin->value} seats" : 'seats';
        $on = $flight ? " on {$flight}" : '';

        return BusinessRuleException::make($code,
            "Your quota{$on} is full: all {$given} {$what} given to you are used (sold or held). The aircraft may still have free seats, but they are not in your quota — ask the airline for more seats.",
            ['flight' => $flight, 'seats' => $given, 'cabin' => $cabin?->value]);
    }

    /**
     * Seats kept by active holds that have no name yet. Holds only keep seats while the allocation takes names.
     */
    public function heldSeats(AgencyAllocation $allocation, ?CabinClass $cabin = null, ?AgencyAllocationFare $bucket = null, ?int $exceptHoldId = null): int
    {
        $allocation->loadMissing('outboundFlight');
        if (! $allocation->isOpenForNames()) {
            return 0;
        }

        return (int) AgencyHold::query()
            ->where('agency_allocation_id', $allocation->id)
            ->where('status', AgencyHold::ACTIVE)
            ->when($cabin, fn ($q) => $q->where('cabin_class', $cabin->value))
            ->when($bucket, fn ($q) => $q->where('agency_allocation_fare_id', $bucket->id))
            ->when($exceptHoldId, fn ($q) => $q->whereKeyNot($exceptHoldId))
            ->get()
            ->sum(fn (AgencyHold $h) => max(0, $h->seats - $this->namedOnHold($h)));
    }

    /** Passengers (not infants, not cancelled) whose names were entered on the hold. */
    public function namedOnHold(AgencyHold $hold, ?int $exceptPassengerId = null): int
    {
        $hold->loadMissing('allocation');

        return PassengerSegment::query()
            ->where('flight_id', $hold->allocation->outbound_flight_id)
            ->whereNotIn('status', [SegmentStatus::Cancelled])
            ->when($exceptPassengerId, fn ($q) => $q->where('passenger_id', '!=', $exceptPassengerId))
            ->whereHas('passenger', fn ($q) => $q->whereNull('infant_of_passenger_id')
                ->whereHas('booking', fn ($b) => $b->where('agency_hold_id', $hold->id)))
            ->count();
    }

    /** Unnamed seats of active pool holds on a flight: gone for everyone else. */
    public function poolHeldSeats(Flight $flight, ?CabinClass $cabin = null, ?int $exceptHoldId = null): int
    {
        return (int) AgencyHold::query()->with('allocation.outboundFlight')
            ->where('status', AgencyHold::ACTIVE)
            ->when($cabin, fn ($q) => $q->where('cabin_class', $cabin->value))
            ->when($exceptHoldId, fn ($q) => $q->whereKeyNot($exceptHoldId))
            ->whereHas('allocation', fn ($q) => $q->where('mode', AgencyAllocation::POOL)
                ->where(fn ($x) => $x->where('outbound_flight_id', $flight->id)->orWhere('return_flight_id', $flight->id)))
            ->get()
            // like heldSeats: a hold keeps seats only while its allocation takes names
            ->filter(fn (AgencyHold $h) => $h->allocation->isOpenForNames())
            ->sum(fn (AgencyHold $h) => max(0, $h->seats - $this->namedOnHold($h)));
    }

    /** Passengers on the flight that no fixed allocation pays for: direct sales and pool sales. */
    private function soldOutsideFixed(Flight $flight)
    {
        return $this->activeAdultSegments()
            ->where('flight_id', $flight->id)
            ->where(fn ($q) => $q->whereNull('agency_allocation_id')
                ->orWhereHas('allocation', fn ($a) => $a->where('mode', AgencyAllocation::POOL)));
    }

    private function activeAdultSegments()
    {
        return PassengerSegment::query()
            ->whereNotIn('status', [SegmentStatus::Cancelled, SegmentStatus::Waitlisted])
            ->whereHas('passenger', fn ($q) => $q->whereNull('infant_of_passenger_id'));
    }

    /** New quota is given on charter flights only; quota already on a scheduled flight keeps working. */
    public function assertQuotaFlight(Flight ...$flights): void
    {
        foreach ($flights as $flight) {
            if (! $flight->isCharter()) {
                throw BusinessRuleException::make('quota_charter_only', "Quota can be given on charter flights only ({$flight->flight_number} is scheduled).");
            }
        }
    }

    private function assertAgencyContracted(int $agencyId, int $airlineId): void
    {
        if (! Agency::sellsFor($agencyId, $airlineId)) {
            throw BusinessRuleException::make('agency_not_contracted', 'This agency has no active contract with the airline.');
        }
    }

    /** @param array<string, mixed> $data */
    private function assertNotDuplicate(array $data, ?AgencyAllocation $allocation): void
    {
        $exists = AgencyAllocation::query()
            ->where('agency_id', $data['agency_id'])
            ->where('outbound_flight_id', $data['outbound_flight_id'])
            ->where('return_flight_id', $data['return_flight_id'] ?? null)
            ->when($allocation?->exists, fn ($q) => $q->whereKeyNot($allocation->id))
            ->exists();

        if ($exists) {
            throw BusinessRuleException::make('allocation_exists', 'This agency already has an allocation on these flights.');
        }
    }

    /** @param array<int, array<string, mixed>> $fares */
    private function syncFares(AgencyAllocation $allocation, array $fares): void
    {
        $keep = [];
        foreach ($fares as $row) {
            $bucket = isset($row['id']) ? $allocation->fares()->find($row['id']) : null;
            $bucket ??= $allocation->fares()->make();
            $bucket->fill([
                'fare_id' => $row['fare_id'] ?? null,
                'cabin_class' => $row['cabin_class'],
                'seats' => $row['seats'] ?? 0,
                'min_fare_seats' => $row['min_fare_seats'] ?? 0,
                'fare_amount' => $row['fare_id'] ?? null ? null : ($row['fare_amount'] ?? 0),
                'fare_max_amount' => $row['fare_id'] ?? null ? null : ($row['fare_max_amount'] ?? null),
                'tax_amount' => $row['fare_id'] ?? null ? null : ($row['tax_amount'] ?? 0),
                'child_discount_percent' => $row['fare_id'] ?? null ? 0 : ($row['child_discount_percent'] ?? 0),
                'infant_discount_percent' => $row['fare_id'] ?? null ? 0 : ($row['infant_discount_percent'] ?? 0),
            ])->save();
            $keep[] = $bucket->id;
        }

        $removed = $allocation->fares()->whereNotIn('id', $keep)->get();
        foreach ($removed as $bucket) {
            if ($this->usedFareSeats($bucket) > 0) {
                throw BusinessRuleException::make('fare_in_use', 'A fare that already has passengers cannot be removed.');
            }
            $bucket->delete();
        }
    }
}
