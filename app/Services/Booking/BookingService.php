<?php

namespace App\Services\Booking;

use App\Enums\ActivityChannel;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\CabinClass;
use App\Enums\PassengerType;
use App\Enums\SegmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AgencyAllocation;
use App\Models\AgencyAllocationFare;
use App\Models\AgencyHold;
use App\Models\Booking;
use App\Models\CheckedBaggage;
use App\Models\Fare;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\PassengerSegment;
use App\Models\SsrCode;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Agency\AccountService;
use App\Services\Allocation\AllocationService;
use App\Services\Fare\FareQuoteService;
use App\Services\Inventory\InventoryService;
use App\Support\PassengerAge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creating and changing bookings. The only place that writes bookings / passengers / segments
 * (agency portal, agency API, Excel import, back office and DCS go-show all end up here).
 */
class BookingService
{
    /** While creating an on-hold booking: segments get their ticket numbers only when issued */
    private bool $deferTickets = false;

    /** While creating a booking sent with waitlist: false — a full allocation refuses instead of waitlisting */
    private bool $refuseWaitlist = false;

    /** Set by the OT import: a full allocation waitlists the passenger even when the airline did not make it a waitlist quota */
    private bool $waitlistWhenFull = false;

    /** While creating an open-jaw charter trip: nothing is priced or charged (charters are paid by contract) */
    private bool $freeOfCharge = false;

    /** While copying a passenger's change to the same person in the linked open-jaw booking */
    private bool $mirroring = false;

    /** Passenger attributes copied from input as-is (after normalisation). */
    private const PASSENGER_FIELDS = [
        'first_name', 'middle_name', 'last_name', 'gender', 'date_of_birth', 'nationality', 'person_code',
        'document_type', 'document_number', 'document_issuing_country', 'document_issued_at', 'document_expires_at',
        'email', 'phone', 'emergency_contact', 'remark',
    ];

    public function __construct(
        private readonly AllocationService $allocations,
        private readonly PassengerRules $rules,
        private readonly PnrGenerator $pnr,
        private readonly TicketNumberGenerator $tickets,
        private readonly ActivityLogger $logger,
        private readonly InventoryService $inventory,
        private readonly AccountService $accounts,
        private readonly FareQuoteService $quotes,
    ) {}

    /**
     * @param array{allocation_id?: ?int, return_allocation_id?: ?int, flight_ids?: array<int>, contact_email?: ?string,
     *              contact_phone?: ?string, passengers: array<int, array<string, mixed>>} $data
     */
    public function create(array $data, User $actor, BookingSource $source, bool $goShow = false): Booking
    {
        if ($this->isInterline($data)) {
            return $this->createOpenJaw($data, $actor, $source);
        }

        $this->deferTickets = ! empty($data['on_hold']);
        $this->refuseWaitlist = array_key_exists('waitlist', $data) && ! $data['waitlist'];
        try {
            return $this->createBooking($data, $actor, $source, $goShow);
        } finally {
            $this->deferTickets = false;
            $this->refuseWaitlist = false;
        }
    }

    /**
     * Runs $create with full allocations waitlisting instead of refusing. Only for internal callers (the OT import):
     * the waitlist flag of a booking request can never turn this on.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @return T
     */
    public function waitlistingWhenFull(callable $create): mixed
    {
        $this->waitlistWhenFull = true;
        try {
            return $create();
        } finally {
            $this->waitlistWhenFull = false;
        }
    }

    /** A return on an allocation of another airline: an open-jaw trip */
    private function isInterline(array $data): bool
    {
        if (empty($data['allocation_id']) || empty($data['return_allocation_id'])) {
            return false;
        }
        $airlines = AgencyAllocation::query()->whereKey([$data['allocation_id'], $data['return_allocation_id']])->pluck('airline_id');

        return $airlines->unique()->count() > 1;
    }

    /**
     * Open jaw (charters): out on one airline's allocation, back on another's. A booking is one airline's, so the trip is
     * two bookings — linked, and each passenger linked to themselves in the other one. The agency must be allowed open
     * jaw (system administrator), both flights are charters, the return lands where the outbound took off after it
     * arrived. Charters are paid by contract: nothing is priced or charged, and the tickets are issued at once (no TL).
     * Each leg can be cancelled on its own.
     *
     * @param  array<string, mixed>  $data
     */
    private function createOpenJaw(array $data, User $actor, BookingSource $source): Booking
    {
        if (! empty($data['on_hold']) || ! empty($data['hold_id'])) {
            throw BusinessRuleException::make('open_jaw_no_hold', 'An open-jaw charter is ticketed at once: it cannot be held.');
        }

        return DB::transaction(function () use ($data, $actor, $source) {
            $with = ['agency', 'outboundFlight.origin', 'outboundFlight.destination'];
            $outbound = AgencyAllocation::query()->with($with)->findOrFail($data['allocation_id']);
            $return = AgencyAllocation::query()->with($with)->findOrFail($data['return_allocation_id']);
            $this->assertOpenJaw($outbound, $return);

            $base = collect($data)->except(['return_allocation_id', 'hold_id', 'on_hold'])->all();
            $this->freeOfCharge = true;
            try {
                $first = $this->createBooking(['allocation_id' => $outbound->id] + $base, $actor, $source, false);
                $second = $this->createBooking(['allocation_id' => $return->id] + $base, $actor, $source, false);
            } finally {
                $this->freeOfCharge = false;
            }

            $first->update(['linked_booking_id' => $second->id]);
            $second->update(['linked_booking_id' => $first->id]);
            // the same people, created in the same order (an infant right after its adult)
            $theirs = $second->passengers()->orderBy('id')->get()->values();
            foreach ($first->passengers()->orderBy('id')->get()->values() as $i => $passenger) {
                $other = $theirs[$i];
                $passenger->update(['linked_passenger_id' => $other->id]);
                $other->update(['linked_passenger_id' => $passenger->id]);
            }
            $this->logger->log($this->channel($source), 'booking.open_jaw', "PNR {$first->pnr} + {$second->pnr}", $first);

            return $first->load(['passengers.segments.flight', 'passengers.infant'])->setRelation('linkedBooking', $second);
        });
    }

    private function assertOpenJaw(AgencyAllocation $outbound, AgencyAllocation $return): void
    {
        $out = $outbound->outboundFlight;
        $back = $return->outboundFlight;
        $fail = fn (string $code, string $message) => throw BusinessRuleException::make($code, $message);

        if ($return->agency_id !== $outbound->agency_id) {
            $fail('return_allocation_mismatch', 'The return allocation belongs to another agency.');
        }
        if (! $outbound->agency?->open_jaw) {
            $fail('open_jaw_not_allowed', 'This agency may not combine two airlines (open jaw is off).');
        }
        if (! $out->isCharter() || ! $back->isCharter()) {
            $fail('open_jaw_charter_only', 'Open jaw combines charter flights only.');
        }
        if ($outbound->return_flight_id || $return->return_flight_id) {
            $fail('open_jaw_one_way', 'Open jaw combines two one-way allocations.');
        }
        if ($back->destination_airport_id !== $out->origin_airport_id) {
            $fail('open_jaw_route', "The return must land at {$out->origin?->iata_code}, where the outbound departs.");
        }
        if ($back->scheduled_departure_at->lte($out->scheduled_arrival_at)) {
            $fail('open_jaw_time', 'The return must depart after the outbound flight arrives.');
        }
    }

    /** @param array<string, mixed> $data */
    private function createBooking(array $data, User $actor, BookingSource $source, bool $goShow): Booking
    {
        return DB::transaction(function () use ($data, $actor, $source, $goShow) {
            $allocation = isset($data['allocation_id'])
                ? AgencyAllocation::query()->with(['cabins', 'fares.fare'])->lockForUpdate()->findOrFail($data['allocation_id'])
                : null;
            $hold = isset($data['hold_id']) ? AgencyHold::query()->lockForUpdate()->findOrFail($data['hold_id']) : null;
            if ($hold) {
                if (! $hold->isActive() || (int) $hold->agency_allocation_id !== (int) $allocation?->id) {
                    throw BusinessRuleException::make('hold_not_usable', 'This hold is released or belongs to another allocation.');
                }
                if (count($data['passengers']) > $hold->seats - $this->allocations->namedOnHold($hold)) {
                    throw BusinessRuleException::make('hold_full', 'More passengers than the seats left on the hold.');
                }
            }
            $returnAllocation = isset($data['return_allocation_id'])
                ? AgencyAllocation::query()->with(['cabins', 'fares.fare'])->lockForUpdate()->findOrFail($data['return_allocation_id'])
                : null;

            $flights = $this->resolveFlights($data, $allocation, $returnAllocation);
            $firstFlight = $flights->first();

            if ($allocation) {
                $this->assertAllocationUsable($allocation, $actor);
            }
            if ($returnAllocation) {
                $this->assertAllocationUsable($returnAllocation, $actor);
                if ($returnAllocation->agency_id !== $allocation?->agency_id) {
                    throw BusinessRuleException::make('return_allocation_mismatch', 'The return allocation belongs to another agency.');
                }
            }

            $booking = Booking::create([
                'pnr' => $this->pnr->generate(),
                'airline_id' => $firstFlight->airline_id,
                'agency_id' => $allocation?->agency_id,
                'agency_allocation_id' => $allocation?->id,
                'agency_hold_id' => $hold?->id,
                'source' => $source,
                'status' => BookingStatus::Confirmed,
                'contact_email' => $data['contact_email'] ?? null,
                'contact_phone' => $data['contact_phone'] ?? null,
                'created_by' => $actor->id,
            ]);

            $waitlisted = false;
            foreach ($data['passengers'] as $row) {
                // a hold fixes the cabin and the fare of its passengers
                $row = $hold ? array_merge($row, [
                    'cabin_class' => $hold->cabin_class->value,
                    'allocation_fare_id' => $hold->agency_allocation_fare_id ?? ($row['allocation_fare_id'] ?? null),
                    'fare_id' => $hold->fare_id ?? ($row['fare_id'] ?? null),
                ]) : $row;
                $waitlisted = $this->addPassenger($booking, $flights, $row, $allocation, $returnAllocation, $goShow, $hold) || $waitlisted;
            }

            if ($waitlisted) {
                if ($this->deferTickets) {
                    throw BusinessRuleException::make('hold_waitlisted', 'A waitlisted booking cannot be held: book it confirmed or without hold.');
                }
                $booking->update(['status' => BookingStatus::Waitlisted]);
            }

            if ($this->deferTickets) {
                // seats kept until the fare's ticket time limit; nothing is charged before the tickets are issued
                $booking->update(['status' => BookingStatus::OnHold, 'ticketing_deadline_at' => $this->ticketingDeadline($booking)]);
            }

            $this->accounts->syncBooking($booking);

            $this->logger->log($this->channel($source), 'booking.created',
                "PNR {$booking->pnr}, ".count($data['passengers']).' passenger(s)', $booking, $firstFlight);

            return $booking->load(['passengers.segments.flight', 'passengers.infant']);
        });
    }

    /**
     * Earliest ticket time limit of the booking's fares: each fare class gives "hours after booking" and / or
     * "hours before departure" (the earlier wins). A fare without a TL cannot be held.
     */
    private function ticketingDeadline(Booking $booking): Carbon
    {
        $segments = PassengerSegment::query()->with(['fare.fareClass', 'flight'])
            ->whereHas('passenger', fn ($q) => $q->where('booking_id', $booking->id))->get();

        $deadlines = $segments->map(function (PassengerSegment $segment) use ($booking) {
            $class = $segment->fare?->fareClass;
            $limits = array_filter([
                $class?->ticket_time_limit_hours ? $booking->created_at->copy()->addHours($class->ticket_time_limit_hours) : null,
                $class?->ticket_time_limit_before_departure_hours !== null
                    ? $segment->flight->departureAt()->copy()->subHours($class->ticket_time_limit_before_departure_hours) : null,
            ]);

            return $limits ? min($limits) : null;
        })->filter();

        if ($deadlines->count() < $segments->count() || $deadlines->isEmpty()) {
            throw BusinessRuleException::make('no_time_limit', 'The fare has no ticket time limit: issue the tickets now instead of holding.');
        }
        $deadline = $deadlines->min();
        if ($deadline->lte(now())) {
            throw BusinessRuleException::make('time_limit_passed', 'The ticket time limit of this fare has already passed: issue the tickets now.');
        }

        return $deadline;
    }

    /** Issue the tickets of an on-hold booking (before its ticket time limit); an agency's account is charged now. */
    public function issueTickets(Booking $booking, ActivityChannel $channel): Booking
    {
        return DB::transaction(function () use ($booking, $channel) {
            $booking = Booking::query()->with('airline')->lockForUpdate()->findOrFail($booking->id);
            if ($booking->status !== BookingStatus::OnHold) {
                throw BusinessRuleException::make('not_on_hold', 'Only a booking on hold waits for its tickets.');
            }
            if ($booking->ticketing_deadline_at?->lte(now())) {
                throw BusinessRuleException::make('time_limit_passed', 'The ticket time limit has passed.');
            }

            foreach (Passenger::query()->where('booking_id', $booking->id)->get() as $passenger) {
                PassengerSegment::query()->where('passenger_id', $passenger->id)->whereNull('ticket_number')
                    ->where('status', '!=', SegmentStatus::Cancelled->value)
                    ->update(['ticket_number' => $this->tickets->for($booking->airline, $passenger)]);
            }
            $booking->update(['status' => BookingStatus::Confirmed, 'ticketing_deadline_at' => null]);
            $this->accounts->syncBooking($booking);

            $this->logger->log($channel, 'booking.ticketed', "PNR {$booking->pnr}", $booking);

            return $booking->load(['passengers.segments.flight', 'passengers.infant']);
        });
    }

    /** Cancels the on-hold bookings whose ticket time limit has passed (scheduled). Returns how many. */
    public function cancelExpiredHolds(): int
    {
        $expired = Booking::query()->where('status', BookingStatus::OnHold)->where('ticketing_deadline_at', '<=', now())->get();
        foreach ($expired as $booking) {
            foreach ($booking->passengers()->whereNull('infant_of_passenger_id')->get() as $passenger) {
                $this->cancelPassenger($passenger, ActivityChannel::System, 'Ticket time limit passed');
            }
            $booking->update(['status' => BookingStatus::Cancelled, 'ticketing_deadline_at' => null]);
        }

        return $expired->count();
    }

    /**
     * Change passenger details. Cabin / fare changes are re-checked against the allocation.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePassenger(Passenger $passenger, array $data, User $actor, ActivityChannel $channel): Passenger
    {
        return DB::transaction(function () use ($passenger, $data, $actor, $channel) {
            $passenger = Passenger::query()->with(['booking.allocation.cabins', 'booking.allocation.fares.fare', 'segments.flight.origin', 'segments.flight.destination', 'infant.segments'])
                ->lockForUpdate()->findOrFail($passenger->id);
            $booking = $passenger->booking;
            $allocation = $booking->allocation;
            $segments = $passenger->segments->where('status', '!=', SegmentStatus::Cancelled);
            $firstFlight = $segments->first()?->flight;

            if (! $firstFlight) {
                throw BusinessRuleException::make('passenger_cancelled', 'This passenger has no active flights.');
            }

            if ($allocation && $channel !== ActivityChannel::Dcs) {
                $this->assertAllocationUsable($allocation, $actor);
            }

            $attributes = $this->passengerAttributes(array_merge($passenger->only(self::PASSENGER_FIELDS), $data));
            $infantData = array_key_exists('infant', $data) ? $data['infant'] : ($passenger->infant ? $passenger->infant->only(self::PASSENGER_FIELDS) : null);

            $this->rules->validate($firstFlight, $attributes, $infantData,
                in_array($channel, [ActivityChannel::Agency, ActivityChannel::AgencyApi], true), $this->checksPassportExpiry($passenger->booking));
            $this->assertNotDuplicate($segments->pluck('flight_id')->all(), $attributes['document_number'] ?? null, $passenger->id);

            $original = $passenger->getOriginal();
            $passenger->fill($attributes + ['type' => PassengerAge::typeOn($attributes['date_of_birth'] ?? null, $firstFlight->departureAt())]);
            $passenger->save();

            if (isset($data['cabin_class']) || array_key_exists('allocation_fare_id', $data) || array_key_exists('fare_id', $data)) {
                $this->changeCabinOrFare($passenger, $segments, $data, $allocation);
            }

            if (array_key_exists('ssr_codes', $data)) {
                foreach ($segments as $segment) {
                    $this->syncSsr($segment, $data['ssr_codes'] ?? [], $booking->airline_id);
                }
            }

            if (array_key_exists('infant', $data)) {
                $this->syncInfant($passenger, $data['infant'], $segments, $allocation);
            }

            $this->accounts->syncBooking($booking);

            $this->logger->logChanges($channel, 'passenger.updated', $passenger, $original,
                "PNR {$booking->pnr}", $firstFlight, $passenger);

            $this->mirrorToLinked($passenger, $data, $actor, $channel);

            return $passenger->refresh()->load(['segments.flight', 'infant.segments']);
        });
    }

    /**
     * More passengers in an existing booking (PNR): on the same flights, from the same allocation(s), so the quota
     * limits them (and the aircraft's infant limit). An on-hold booking keeps them unticketed; an open-jaw booking adds
     * them to the linked booking too, free.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function addToBooking(Booking $booking, array $rows, User $actor, BookingSource $source): Booking
    {
        return DB::transaction(function () use ($booking, $rows, $actor, $source) {
            $booking = Booking::query()->with(['allocation.cabins', 'allocation.fares.fare'])->lockForUpdate()->findOrFail($booking->id);
            if (in_array($booking->status, [BookingStatus::Cancelled], true)) {
                throw BusinessRuleException::make('booking_cancelled', 'This booking is cancelled.');
            }
            $flightIds = PassengerSegment::query()->whereHas('passenger', fn ($q) => $q->where('booking_id', $booking->id)->whereNull('infant_of_passenger_id'))
                ->where('status', '!=', SegmentStatus::Cancelled->value)->distinct()->pluck('flight_id')->all();
            if ($flightIds === []) {
                throw BusinessRuleException::make('booking_no_flights', 'This booking has no active flights left.');
            }
            $flights = Flight::query()->with(['airline', 'aircraft', 'origin', 'destination'])->whereIn('id', $flightIds)->get()
                ->sortBy('scheduled_departure_at')->values();

            $allocation = $booking->allocation;
            $returnAllocation = null;
            if ($allocation) {
                $this->assertAllocationUsable($allocation, $actor);
                $others = array_diff($flightIds, $allocation->flightIds());
                $returnAllocation = $others ? AgencyAllocation::query()->with(['cabins', 'fares.fare'])
                    ->where('agency_id', $booking->agency_id)->whereIn('outbound_flight_id', $others)->first() : null;
            }

            // the new passengers get the cabin and fares of the ones already in the booking
            $first = Passenger::query()->with('segments')->where('booking_id', $booking->id)->whereNull('infant_of_passenger_id')
                ->orderBy('id')->first();
            $out = $first?->segments->firstWhere('flight_id', $flights->first()->id);
            $back = $returnAllocation ? $first?->segments->firstWhere('flight_id', $returnAllocation->outbound_flight_id) : null;
            $template = array_filter([
                'cabin_class' => $out?->cabin_class?->value,
                'allocation_fare_id' => $out?->agency_allocation_fare_id,
                'fare_id' => $allocation?->uses_published_fares ? $out?->fare_id : null,
                'return_allocation_fare_id' => $back?->agency_allocation_fare_id,
                'return_fare_id' => $returnAllocation?->uses_published_fares ? $back?->fare_id : null,
            ]);

            $this->deferTickets = $booking->status === BookingStatus::OnHold;
            $this->freeOfCharge = $this->freeOfCharge || (bool) $booking->linked_booking_id;
            $added = [];
            try {
                foreach ($rows as $row) {
                    $before = $booking->passengers()->pluck('id')->all();
                    $this->addPassenger($booking, $flights, array_filter($row, fn ($v) => $v !== null) + $template, $allocation, $returnAllocation, false);
                    $added[] = $booking->passengers()->whereNotIn('id', $before)->orderBy('id')->pluck('id')->all();
                }
            } finally {
                $this->deferTickets = false;
                $this->freeOfCharge = false;
            }

            $this->accounts->syncBooking($booking);
            $this->logger->log($this->channel($source), 'booking.passengers_added', "PNR {$booking->pnr}, ".count($rows).' passenger(s)', $booking, $flights->first());

            // open jaw: the same people on the other airline's booking too, linked one to one
            if (! $this->mirroring && $booking->linked_booking_id) {
                $linked = Booking::query()->find($booking->linked_booking_id);
                if ($linked && $linked->status !== BookingStatus::Cancelled) {
                    $before = $linked->passengers()->pluck('id')->all();
                    $this->mirroring = true;
                    try {
                        $this->addToBooking($linked, $rows, $actor, $source);
                    } finally {
                        $this->mirroring = false;
                    }
                    $theirs = $linked->passengers()->whereNotIn('id', $before)->orderBy('id')->pluck('id')->values();
                    foreach (array_merge(...$added) as $i => $id) {
                        if (isset($theirs[$i])) {
                            Passenger::query()->whereKey($id)->update(['linked_passenger_id' => $theirs[$i]]);
                            Passenger::query()->whereKey($theirs[$i])->update(['linked_passenger_id' => $id]);
                        }
                    }
                }
            }

            return $booking->load(['passengers.segments.flight', 'passengers.infant']);
        });
    }

    /**
     * Open jaw: the same person in the other airline's linked booking gets the same name, passport, contact and infant
     * (each booking keeps its own cabin, fare and SSRs). A leg already cancelled is left alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function mirrorToLinked(Passenger $passenger, array $data, User $actor, ActivityChannel $channel): void
    {
        if ($this->mirroring || ! $passenger->linked_passenger_id) {
            return;
        }
        $linked = Passenger::query()->whereKey($passenger->linked_passenger_id)
            ->whereHas('segments', fn ($q) => $q->where('status', '!=', SegmentStatus::Cancelled->value))->first();
        if (! $linked) {
            return;
        }

        $this->mirroring = true;
        try {
            $this->updatePassenger($linked, collect($data)->only([...self::PASSENGER_FIELDS, 'infant'])->all(), $actor, $channel);
        } finally {
            $this->mirroring = false;
        }

        // an infant added on both sides is the same baby
        $mine = $passenger->infant()->first();
        $theirs = $linked->infant()->first();
        if ($mine && $theirs && $mine->linked_passenger_id !== $theirs->id) {
            $mine->update(['linked_passenger_id' => $theirs->id]);
            $theirs->update(['linked_passenger_id' => $mine->id]);
        }
    }

    /** Cancel a passenger (and their infant) on all flights. Checked-in passengers must be un-checked first. */
    public function cancelPassenger(Passenger $passenger, ActivityChannel $channel, ?string $reason = null): void
    {
        DB::transaction(function () use ($passenger, $channel, $reason) {
            $passenger = Passenger::query()->with(['segments', 'infant.segments', 'booking'])->lockForUpdate()->findOrFail($passenger->id);

            if ($passenger->segments->contains(fn (PassengerSegment $s) => $s->isCheckedIn())) {
                throw BusinessRuleException::make('passenger_checked_in', 'Cancel the check-in before cancelling the passenger.');
            }
            $this->assertNoBaggage($passenger->segments, 'cancelling the passenger');

            foreach (array_filter([$passenger, $passenger->infant]) as $person) {
                $person->segments()->update(['status' => SegmentStatus::Cancelled->value, 'seat_number' => null]);
                $person->delete();
            }

            if (! $passenger->booking->passengers()->exists()) {
                $passenger->booking->update(['status' => BookingStatus::Cancelled]);
            }

            $this->accounts->syncBooking($passenger->booking);

            $this->logger->log($channel, 'passenger.cancelled', $reason, $passenger, $passenger->segments->first()?->flight_id, $passenger);
        });
    }

    /**
     * Cancel one flight of a passenger and keep the others — e.g. the return of a round trip after the outbound was
     * flown. The infant's coupon on that flight goes too; the quota seat is freed. Nothing is refunded: an RT price
     * sits on the first coupon. A passenger left with no other active flight is cancelled with cancelPassenger.
     */
    public function cancelSegment(PassengerSegment $segment, ActivityChannel $channel, ?string $reason = null): PassengerSegment
    {
        return DB::transaction(function () use ($segment, $channel, $reason) {
            $segment = PassengerSegment::query()->with(['passenger.booking', 'passenger.infant', 'flight'])->lockForUpdate()->findOrFail($segment->id);
            $passenger = $segment->passenger;

            if ($passenger->isInfant()) {
                throw BusinessRuleException::make('infant_segment', 'An infant flies with their adult: cancel the adult\'s flight.');
            }
            if ($segment->status === SegmentStatus::Cancelled) {
                throw BusinessRuleException::make('segment_cancelled', 'This flight is already cancelled for the passenger.');
            }
            if ($segment->isCheckedIn()) {
                throw BusinessRuleException::make('passenger_checked_in', 'The passenger is checked in, boarded or flown on this flight: cancel the check-in first.');
            }
            $this->assertNoBaggage(collect([$segment]), 'cancelling the flight');

            $others = $passenger->segments()->whereKeyNot($segment->id)->where('status', '!=', SegmentStatus::Cancelled->value)->count();
            if ($others === 0) {
                throw BusinessRuleException::make('last_segment', 'This is the passenger\'s only active flight: cancel the passenger instead.');
            }

            $infantSegment = $passenger->infant?->segments()->where('flight_id', $segment->flight_id)->first();
            foreach (array_filter([$segment, $infantSegment]) as $coupon) {
                $coupon->update(['status' => SegmentStatus::Cancelled, 'seat_number' => null]);
            }

            $this->accounts->syncBooking($passenger->booking);

            $flight = $segment->flight;
            $this->logger->log($channel, 'passenger.segment_cancelled',
                trim("{$flight->flight_number} {$flight->scheduled_departure_at?->toDateString()} cancelled".($reason ? ": {$reason}" : '')),
                $segment, $segment->flight_id, $passenger->id);

            return $segment->refresh();
        });
    }

    /** @param array<int> $segmentIds */
    public function setWaitlisted(array $segmentIds, bool $waitlisted): int
    {
        return DB::transaction(function () use ($segmentIds, $waitlisted) {
            $segments = PassengerSegment::query()->whereIn('id', $segmentIds)->lockForUpdate()->get();

            foreach ($segments as $segment) {
                if ($segment->isCheckedIn()) {
                    throw BusinessRuleException::make('passenger_checked_in', 'Checked-in passengers cannot be waitlisted.');
                }
            }
            if ($waitlisted) {
                $this->assertNoBaggage($segments, 'waitlisting');
            }

            PassengerSegment::query()->whereIn('id', $segments->pluck('id'))
                ->update(['status' => ($waitlisted ? SegmentStatus::Waitlisted : SegmentStatus::Booked)->value, 'seat_number' => null]);

            // a confirmed seat is a written ticket: charge (or refund) the agency account
            Booking::query()->whereIn('id', Passenger::withTrashed()->whereIn('id', $segments->pluck('passenger_id'))->pluck('booking_id'))
                ->get()->each(fn (Booking $b) => $this->accounts->syncBooking($b));

            $this->logger->log(ActivityChannel::Admin, $waitlisted ? 'passenger.waitlisted' : 'passenger.unwaitlisted',
                'Segments: '.$segments->pluck('id')->implode(', '));

            return $segments->count();
        });
    }

    /**
     * Put passengers into one booking (the booking of the first passenger). Empty bookings are removed.
     *
     * @param  array<int>  $passengerIds
     */
    public function mergeIntoOneBooking(array $passengerIds): Booking
    {
        return DB::transaction(function () use ($passengerIds) {
            $passengers = Passenger::query()->with('booking')->whereIn('id', $passengerIds)->get()->sortBy(fn ($p) => array_search($p->id, $passengerIds));
            $target = $passengers->first()->booking;

            if ($passengers->pluck('booking.airline_id')->unique()->count() > 1) {
                throw BusinessRuleException::make('different_airlines', 'Passengers of different airlines cannot share a booking.');
            }

            foreach ($passengers as $passenger) {
                $source = $passenger->booking;
                if ($source->id === $target->id) {
                    continue;
                }
                Passenger::query()->whereIn('id', array_filter([$passenger->id, $passenger->infant?->id]))->update(['booking_id' => $target->id]);
                if (! $source->passengers()->exists()) {
                    $source->delete();
                }
            }

            $this->logger->log(ActivityChannel::Admin, 'booking.merged', "PNR {$target->pnr}", $target);

            return $target->load('passengers');
        });
    }

    /** Move a passenger (with their infant) to a new booking of their own. */
    public function splitPassenger(Passenger $passenger): Booking
    {
        return DB::transaction(function () use ($passenger) {
            $old = $passenger->booking;
            $new = $old->replicate(['pnr']);
            $new->pnr = $this->pnr->generate();
            $new->save();

            Passenger::query()->whereIn('id', array_filter([$passenger->id, $passenger->infant?->id]))->update(['booking_id' => $new->id]);

            $this->logger->log(ActivityChannel::Admin, 'booking.split', "PNR {$old->pnr} → {$new->pnr}", $new);

            return $new->load('passengers');
        });
    }

    /**
     * Back office: move a passenger from one flight to another of the same airline.
     */
    public function rebook(PassengerSegment $segment, Flight $newFlight): PassengerSegment
    {
        return DB::transaction(function () use ($segment, $newFlight) {
            $segment = PassengerSegment::query()->with(['passenger.infant', 'flight'])->lockForUpdate()->findOrFail($segment->id);

            if ($segment->isCheckedIn()) {
                throw BusinessRuleException::make('passenger_checked_in', 'Cancel the check-in before rebooking.');
            }
            $this->assertNoBaggage(collect([$segment]), 'rebooking');
            if ($newFlight->airline_id !== $segment->flight->airline_id) {
                throw BusinessRuleException::make('flight_other_airline', 'The new flight belongs to another airline.');
            }
            if (PassengerSegment::query()->where('passenger_id', $segment->passenger_id)->where('flight_id', $newFlight->id)->exists()) {
                throw BusinessRuleException::make('already_on_flight', 'The passenger is already on this flight.');
            }

            if (! $segment->agency_allocation_fare_id && ! $segment->agency_allocation_id && ! $segment->passenger->booking?->agency_allocation_id
                && $segment->status !== SegmentStatus::Waitlisted) {
                $this->inventory->assertCanSell($newFlight, $segment->cabin_class, $segment->fare_class);
            }

            $oldFlightId = $segment->flight_id;
            foreach (array_filter([$segment->passenger, $segment->passenger->infant]) as $person) {
                PassengerSegment::query()->where('passenger_id', $person->id)->where('flight_id', $oldFlightId)
                    ->update(['flight_id' => $newFlight->id, 'seat_number' => null]);
            }

            $this->logger->log(ActivityChannel::Admin, 'passenger.rebooked', "Flight {$oldFlightId} → {$newFlight->id}",
                $segment, $newFlight, $segment->passenger_id);

            return $segment->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, Flight>  $flights
     * @return bool whether the passenger was waitlisted
     */
    private function addPassenger(Booking $booking, Collection $flights, array $row, ?AgencyAllocation $allocation, ?AgencyAllocation $returnAllocation, bool $goShow, ?AgencyHold $hold = null): bool
    {
        $firstFlight = $flights->first();
        $attributes = $this->passengerAttributes($row);
        $infantData = isset($row['infant']) ? $this->passengerAttributes($row['infant']) : null;
        $cabin = CabinClass::from($row['cabin_class'] ?? CabinClass::Economy->value);
        $type = PassengerAge::typeOn($attributes['date_of_birth'] ?? null, $firstFlight->departureAt());

        if ($type === PassengerType::Infant) {
            throw BusinessRuleException::make('infant_without_adult', 'An infant must be added together with an adult.');
        }

        $this->rules->validate($firstFlight, $attributes, $infantData, $this->fromAgency($booking->source), $this->checksPassportExpiry($booking));
        $this->assertNotDuplicate($flights->pluck('id')->all(), $attributes['document_number'] ?? null);

        $bucket = $this->resolveBucket($allocation, $row['allocation_fare_id'] ?? null, $cabin);
        $returnBucket = $this->resolveBucket($returnAllocation, $row['return_allocation_fare_id'] ?? null, $cabin);

        $waitlisted = false;
        foreach (array_filter([$allocation, $returnAllocation]) as $alloc) {
            try {
                $alloc === $allocation
                    ? $this->allocations->assertCanTake($alloc, $cabin, $bucket, null, $hold)
                    : $this->allocations->assertCanTake($alloc, $cabin, $returnBucket);
            } catch (BusinessRuleException $e) {
                if ((! $alloc->is_waitlist && ! $this->waitlistWhenFull) || $this->refuseWaitlist) {
                    throw $e;
                }
                $waitlisted = true;
            }
        }

        $directFare = isset($row['fare_id']) ? Fare::query()->with('fareClass.rbd')->findOrFail($row['fare_id']) : null;
        $returnFare = isset($row['return_fare_id']) ? Fare::query()->with('fareClass.rbd')->findOrFail($row['return_fare_id']) : null;
        $this->assertPublishedFares($allocation, $returnAllocation, $cabin, $directFare, $returnFare);

        if (! $allocation && ! $goShow) {
            $waitlisted = $this->assertInventory($flights, $cabin, $directFare) || $waitlisted;
        }
        // a pool sells the flight's open seats: its booking class limits apply too (a hold already kept the seats)
        if (! $goShow && ! $hold) {
            if ($allocation?->isPool()) {
                $own = $flights->whereIn('id', $allocation->flightIds());
                $waitlisted = $this->assertInventory($own, $cabin, $directFare ?? $bucket?->fare, $allocation->is_waitlist || $this->waitlistWhenFull) || $waitlisted;
            }
            if ($returnAllocation?->isPool()) {
                $own = $flights->where('id', $returnAllocation->outbound_flight_id);
                $waitlisted = $this->assertInventory($own, $cabin, $returnFare ?? $returnBucket?->fare, $returnAllocation->is_waitlist || $this->waitlistWhenFull) || $waitlisted;
            }
        }

        if ($infantData) {
            foreach ($flights as $flight) {
                $this->assertInfantCapacity($flight);
            }
        }

        $passenger = $booking->passengers()->create($attributes + ['type' => $type]);
        $this->createSegments($passenger, $flights, $cabin, $type, $bucket, $returnBucket, $returnAllocation, $directFare, $row, $waitlisted, $goShow, $returnFare);
        $this->assignQuotas($passenger, $allocation, $returnAllocation);

        if ($infantData) {
            $infant = $booking->passengers()->create($infantData + [
                'type' => PassengerType::Infant,
                'infant_of_passenger_id' => $passenger->id,
            ]);
            $this->createSegments($infant, $flights, $cabin, PassengerType::Infant, $bucket, $returnBucket, $returnAllocation, $directFare, [], $waitlisted, $goShow, $returnFare);
            $this->assignQuotas($infant, $allocation, $returnAllocation);
        }

        return $waitlisted;
    }

    /**
     * @param  Collection<int, Flight>  $flights
     * @param  array<string, mixed>  $row
     */
    private function createSegments(
        Passenger $passenger, Collection $flights, CabinClass $cabin, PassengerType $type,
        ?AgencyAllocationFare $bucket, ?AgencyAllocationFare $returnBucket, ?AgencyAllocation $returnAllocation,
        ?Fare $directFare, array $row, bool $waitlisted, bool $goShow, ?Fare $returnFare = null,
    ): void {
        $ticket = $this->deferTickets ? null : $this->tickets->for($flights->first()->airline, $passenger);

        foreach ($flights->values() as $index => $flight) {
            $isReturnAllocationFlight = $returnAllocation && $flight->id === $returnAllocation->outbound_flight_id;
            $segmentBucket = $isReturnAllocationFlight ? $returnBucket : $bucket;
            // the return allocation's own published fare, when one was chosen
            $segmentFare = $isReturnAllocationFlight ? ($returnFare ?? $directFare) : $directFare;
            // A round-trip price is charged once, on the first coupon it covers.
            $charged = $index === 0 || $isReturnAllocationFlight;
            $price = $charged && ! $this->freeOfCharge ? ($segmentBucket?->priceFor($type) ?? $segmentFare?->priceFor($type)) : null;

            $segment = $passenger->segments()->create([
                'flight_id' => $flight->id,
                'segment_no' => $index + 1,
                'cabin_class' => $cabin,
                'fare_id' => $segmentBucket?->fare_id ?? $segmentFare?->id,
                'agency_allocation_fare_id' => $segmentBucket?->id,
                'fare_class' => $segmentBucket?->fareClass() ?? $segmentFare?->fare_class,
                'ticket_number' => $ticket,
                'fare_amount' => $price['fare'] ?? 0,
                'tax_amount' => $price['tax'] ?? 0,
                'agency_sale_amount' => $charged && ! $this->freeOfCharge ? ($row['agency_sale_amount'] ?? null) : null,
                'currency' => $flight->airline->currency,
                'status' => $waitlisted ? SegmentStatus::Waitlisted : SegmentStatus::Booked,
                'is_go_show' => $goShow,
            ]);

            if (! empty($row['ssr_codes'])) {
                $this->syncSsr($segment, $row['ssr_codes'], $flight->airline_id);
            }

            if (! empty($row['prepaid_baggage']['pieces']) || ! empty($row['prepaid_baggage']['weight_kg'])) {
                $segment->prepaidBaggage()->create([
                    'pieces' => $row['prepaid_baggage']['pieces'] ?? 0,
                    'weight_kg' => $row['prepaid_baggage']['weight_kg'] ?? 0,
                    'created_by' => auth()->id(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, Flight>
     */
    private function resolveFlights(array $data, ?AgencyAllocation $allocation, ?AgencyAllocation $returnAllocation): Collection
    {
        $ids = $allocation
            ? array_merge($allocation->flightIds(), $returnAllocation ? [$returnAllocation->outbound_flight_id] : [])
            : ($data['flight_ids'] ?? []);

        if ($ids === []) {
            throw BusinessRuleException::make('no_flights', 'A booking needs at least one flight.');
        }

        $flights = Flight::query()->with(['airline', 'aircraft', 'origin', 'destination'])->whereIn('id', $ids)->get()
            ->sortBy('scheduled_departure_at')->values();

        if ($flights->count() !== count(array_unique($ids))) {
            throw BusinessRuleException::make('flight_not_found', 'One of the flights does not exist.');
        }

        if ($flights->pluck('airline_id')->unique()->count() > 1) {
            throw BusinessRuleException::make('different_airlines', 'All flights of a booking must belong to one airline.');
        }

        return $flights;
    }

    private function assertAllocationUsable(AgencyAllocation $allocation, User $actor): void
    {
        if ($actor->agency_id && (int) $actor->agency_id !== (int) $allocation->agency_id) {
            throw BusinessRuleException::make('allocation_other_agency', 'This allocation belongs to another agency.', status: 403);
        }

        if ($actor->isAgencyUser()) {
            $allocation->assertAgencyActive();
        }

        if ($actor->isAgencyUser() && ! $allocation->isOpenForNames()) {
            throw BusinessRuleException::make('names_deadline_passed', $allocation->namesClosedMessage());
        }
    }

    private function resolveBucket(?AgencyAllocation $allocation, ?int $bucketId, CabinClass $cabin): ?AgencyAllocationFare
    {
        if (! $allocation) {
            return null;
        }

        if (! $allocation->uses_fare_quotas) {
            return null;
        }

        if (! $bucketId) {
            if ($this->freeOfCharge) {
                return null;
            }
            throw BusinessRuleException::make('fare_required', 'Choose a fare for this allocation.');
        }

        $bucket = $allocation->fares->firstWhere('id', $bucketId);
        if (! $bucket) {
            throw BusinessRuleException::make('fare_not_in_allocation', 'The chosen fare does not belong to this allocation.');
        }

        if ($bucket->cabin_class !== $cabin) {
            throw BusinessRuleException::make('fare_wrong_cabin', 'The chosen fare is for another cabin.');
        }

        return $bucket;
    }

    /** Oyu Tolgoi's agency (OT import layout): passport dates are not checked for its workers */
    private function checksPassportExpiry(?Booking $booking): bool
    {
        return ! $booking?->agency?->importsOtReport();
    }

    /** @param array<int> $flightIds */
    /** Bookings an agency makes (portal, partner API, Excel): the passport expiry must be given on international flights */
    private function fromAgency(BookingSource|string|null $source): bool
    {
        $source = $source instanceof BookingSource ? $source : BookingSource::tryFrom((string) $source);

        return in_array($source, [BookingSource::Agency, BookingSource::AgencyApi, BookingSource::Import], true);
    }

    private function assertNotDuplicate(array $flightIds, ?string $documentNumber, ?int $exceptPassengerId = null): void
    {
        if (! $documentNumber) {
            return;
        }

        $existing = PassengerSegment::query()
            ->with('passenger.booking.agency')
            ->whereIn('flight_id', $flightIds)
            ->whereNotIn('status', [SegmentStatus::Cancelled])
            ->whereHas('passenger', fn ($q) => $q->where('document_number', $documentNumber)
                ->when($exceptPassengerId, fn ($x) => $x->whereKeyNot($exceptPassengerId)))
            ->first();

        if ($existing) {
            $by = $existing->passenger->booking->agency?->name ?? 'the airline';
            throw BusinessRuleException::make('duplicate_passenger',
                "Passenger with document {$documentNumber} is already booked on this flight (by {$by}, PNR {$existing->passenger->booking->pnr}).");
        }
    }

    /**
     * RBD limits of a direct (non-allocation) sale. A sold-out class waitlists the passenger when its fare class allows it.
     *
     * @param  Collection<int, Flight>  $flights
     * @return bool whether the passenger must be waitlisted
     */
    /**
     * An allocation selling at published fares needs a fare base of the fare settings on each of its flights,
     * bookable now (route, dates, advance booking, stay, upgrade class…); outbound + return must combine.
     */
    private function assertPublishedFares(?AgencyAllocation $allocation, ?AgencyAllocation $returnAllocation, CabinClass $cabin, ?Fare $fare, ?Fare $returnFare): void
    {
        if ($this->freeOfCharge) {
            return;
        }
        if ($allocation?->uses_published_fares) {
            if (! $fare) {
                throw BusinessRuleException::make('fare_required', 'Choose a fare for this allocation.');
            }
            $this->quotes->assertBookable($fare, $allocation->outboundFlight, $allocation->returnFlight, $cabin);
        }
        if ($returnAllocation?->uses_published_fares) {
            if (! $returnFare) {
                throw BusinessRuleException::make('return_fare_required', 'Choose a fare for the return allocation.');
            }
            $this->quotes->assertBookable($returnFare, $returnAllocation->outboundFlight, null, $cabin);
        }
        if ($fare && $returnFare) {
            $this->quotes->assertCombinable($fare, $returnFare);
        }
    }

    private function assertInventory(Collection $flights, CabinClass $cabin, ?Fare $fare, bool $waitlist = false): bool
    {
        foreach ($flights as $flight) {
            try {
                $this->inventory->assertCanSell($flight, $cabin, $fare?->fare_class);
            } catch (BusinessRuleException $e) {
                if (! $waitlist && ! $fare?->fareClass?->waitlist) {
                    throw $e;
                }

                return true;
            }
        }

        return false;
    }

    private function assertInfantCapacity(Flight $flight): void
    {
        $max = $flight->aircraft?->max_infants;
        if (! $max) {
            return;
        }

        $infants = PassengerSegment::query()->where('flight_id', $flight->id)
            ->whereNotIn('status', [SegmentStatus::Cancelled])
            ->whereHas('passenger', fn ($q) => $q->whereNotNull('infant_of_passenger_id'))
            ->count();

        if ($infants >= $max) {
            throw BusinessRuleException::make('infants_full', "Flight {$flight->flight_number} allows only {$max} infant(s).");
        }
    }

    /**
     * @param  Collection<int, PassengerSegment>  $segments
     * @param  array<string, mixed>  $data
     */
    private function changeCabinOrFare(Passenger $passenger, Collection $segments, array $data, ?AgencyAllocation $allocation): void
    {
        $first = $segments->first();
        $cabin = isset($data['cabin_class']) ? CabinClass::from($data['cabin_class']) : $first->cabin_class;
        $bucketId = array_key_exists('allocation_fare_id', $data) ? $data['allocation_fare_id'] : $first->agency_allocation_fare_id;

        if ($segments->contains(fn (PassengerSegment $s) => $s->isCheckedIn()) && $cabin !== $first->cabin_class) {
            throw BusinessRuleException::make('passenger_checked_in', 'Change the cabin by giving a new seat at check-in.');
        }

        $bucket = $this->resolveBucket($allocation, $bucketId, $cabin);
        if ($allocation && ($cabin !== $first->cabin_class || $bucket?->id !== $first->agency_allocation_fare_id)) {
            $this->allocations->assertCanTake($allocation, $cabin, $bucket, $passenger->id, $passenger->booking->hold);
        }

        $directFare = ! $allocation && isset($data['fare_id']) ? Fare::query()->find($data['fare_id']) : null;
        $type = $passenger->type ?? PassengerType::Adult;

        if (! $allocation) {
            $fareClass = $directFare?->fare_class ?? $first->fare_class;
            if ($cabin !== $first->cabin_class || $fareClass !== $first->fare_class) {
                foreach ($segments->where('status', '!=', SegmentStatus::Waitlisted) as $segment) {
                    $this->inventory->assertCanSell($segment->flight, $cabin, $fareClass, 1, $passenger->id);
                }
            }
        }

        foreach ($segments->values() as $index => $segment) {
            $price = $index === 0 ? ($bucket?->priceFor($type) ?? $directFare?->priceFor($type)) : null;
            $segment->update(array_filter([
                // a sale-side cabin change: the ticket is for the new cabin too
                'cabin_class' => $cabin,
                'ticketed_cabin_class' => $cabin,
                'agency_allocation_fare_id' => $bucket?->id,
                'fare_id' => $bucket?->fare_id ?? $directFare?->id ?? $segment->fare_id,
                'fare_class' => $bucket?->fareClass() ?? $directFare?->fare_class ?? $segment->fare_class,
                'fare_amount' => $price['fare'] ?? null,
                'tax_amount' => $price['tax'] ?? null,
            ], fn ($v) => $v !== null));
        }

        if ($passenger->infant) {
            PassengerSegment::query()->where('passenger_id', $passenger->infant->id)->update(['cabin_class' => $cabin->value, 'ticketed_cabin_class' => $cabin->value]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $infantData
     * @param  Collection<int, PassengerSegment>  $segments
     */
    private function syncInfant(Passenger $adult, ?array $infantData, Collection $segments, ?AgencyAllocation $allocation): void
    {
        $infant = $adult->infant;

        if ($infantData === null) {
            if ($infant) {
                if ($infant->segments->contains(fn (PassengerSegment $s) => $s->isCheckedIn())) {
                    throw BusinessRuleException::make('passenger_checked_in', 'Cancel the check-in before removing the infant.');
                }
                $infant->segments()->update(['status' => SegmentStatus::Cancelled->value]);
                $infant->delete();
            }

            return;
        }

        $attributes = $this->passengerAttributes($infantData) + ['type' => PassengerType::Infant];

        if ($infant) {
            $infant->update($attributes);

            return;
        }

        foreach ($segments as $segment) {
            $this->assertInfantCapacity($segment->flight);
        }

        $infant = $adult->booking->passengers()->create($attributes + ['infant_of_passenger_id' => $adult->id]);
        $flights = $segments->pluck('flight');
        $first = $segments->first();
        $bucket = $first->allocationFare;
        $this->createSegments($infant, $flights, $first->cabin_class, PassengerType::Infant, $bucket, null, null,
            $allocation && ! $allocation->uses_published_fares ? null : $first->fare, [], $first->status === SegmentStatus::Waitlisted, $first->is_go_show);
        // the infant's coupons come from the same quotas as its adult's
        foreach ($segments as $adultSegment) {
            PassengerSegment::query()->where('passenger_id', $infant->id)->where('flight_id', $adultSegment->flight_id)
                ->update(['agency_allocation_id' => $adultSegment->agency_allocation_id]);
        }
    }

    /**
     * The quota each coupon was sold from: the return allocation's flight from it, the booking allocation's flights
     * from that one (a round trip on two quotas counts on both).
     */
    private function assignQuotas(Passenger $passenger, ?AgencyAllocation $allocation, ?AgencyAllocation $returnAllocation): void
    {
        foreach ($passenger->segments()->get(['id', 'flight_id']) as $segment) {
            $quota = match (true) {
                $returnAllocation && $segment->flight_id === $returnAllocation->outbound_flight_id => $returnAllocation->id,
                $allocation && in_array($segment->flight_id, $allocation->flightIds(), true) => $allocation->id,
                default => null,
            };
            if ($quota) {
                PassengerSegment::query()->whereKey($segment->id)->update(['agency_allocation_id' => $quota]);
            }
        }
    }

    /** @param array<string> $codes */
    private function syncSsr(PassengerSegment $segment, array $codes, int $airlineId): void
    {
        $codes = array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), $codes)));

        $ids = SsrCode::query()->whereIn('code', $codes)
            ->whereIn('id', fn ($q) => $q->select('ssr_code_id')->from('airline_ssrs')->where('airline_id', $airlineId))
            ->pluck('id');

        if ($ids->count() !== count($codes)) {
            throw BusinessRuleException::make('ssr_not_offered', 'One of the SSR codes is not offered by this airline.');
        }

        $segment->ssrCodes()->sync($ids);
    }

    /**
     * Normalise passenger input: names & documents upper-case, empty strings to null.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function passengerAttributes(array $row): array
    {
        $attributes = [];
        foreach (self::PASSENGER_FIELDS as $field) {
            if (! array_key_exists($field, $row)) {
                continue;
            }
            $value = $row[$field];
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
            if ($value !== null && in_array($field, ['first_name', 'middle_name', 'last_name', 'nationality', 'document_number', 'document_issuing_country', 'person_code'], true)) {
                $value = mb_strtoupper($value);
            }
            $attributes[$field] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $attributes;
    }

    private function channel(BookingSource $source): ActivityChannel
    {
        return match ($source) {
            BookingSource::Agency, BookingSource::Import => ActivityChannel::Agency,
            BookingSource::AgencyApi => ActivityChannel::AgencyApi,
            BookingSource::Counter => ActivityChannel::Dcs,
            BookingSource::Admin => ActivityChannel::Admin,
        };
    }

    /**
     * Bags can be accepted before the check-in — a passenger leaving the flight must not leave them behind.
     *
     * @param  Collection<int, PassengerSegment>  $segments
     */
    private function assertNoBaggage(Collection $segments, string $action): void
    {
        if (CheckedBaggage::query()->whereIn('passenger_segment_id', $segments->pluck('id'))->exists()) {
            throw BusinessRuleException::make('baggage_not_offloaded', "Remove the passenger's baggage before {$action}.");
        }
    }
}
