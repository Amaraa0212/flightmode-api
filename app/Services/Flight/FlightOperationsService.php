<?php

namespace App\Services\Flight;

use App\Enums\ActivityChannel;
use App\Enums\FlightServiceType;
use App\Enums\FlightStatus;
use App\Enums\SegmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Aircraft;
use App\Models\Airport;
use App\Models\Announcement;
use App\Models\Flight;
use App\Models\PassengerSegment;
use App\Models\ServiceTemplate;
use App\Services\ActivityLogger;
use App\Services\Integrations\Chinggis\ChinggisSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Flight life cycle and operational settings (legacy "flight manager" + DCS open / close).
 *
 *   scheduled → checkin_open → checkin_closed → gate_closed → departed
 *        (cancelled from any state before departure)
 */
class FlightOperationsService
{
    /** Fields a flight series writes on its flights. */
    private const SERIES_FIELDS = [
        'aircraft_id', 'flight_number', 'service_type', 'origin_airport_id', 'destination_airport_id', 'scheduled_departure_at',
        'scheduled_arrival_at', 'gate', 'no_baggage_rule',
    ];

    public function __construct(
        private readonly ActivityLogger $logger,
        private readonly ChinggisSync $chinggis,
    ) {}

    /** @param array<string, mixed> $data */
    public function update(Flight $flight, array $data, bool $notify = false): Flight
    {
        $this->assertCanBecomeCharter($flight, $data['service_type'] ?? null);
        $original = $flight->getOriginal();
        $flight->fill($data);
        $this->assertScheduleEditable($flight);
        // a series flight changed by hand keeps its own schedule when the series is saved again
        if ($flight->flight_series_id && $flight->isDirty(self::SERIES_FIELDS)) {
            $flight->is_series_override = true;
        }
        $flight->save();

        $this->logger->logChanges(ActivityChannel::Admin, 'flight.updated', $flight, $original,
            $flight->flight_number, $flight);

        if ($flight->wasChanged(['scheduled_departure_at', 'scheduled_arrival_at', 'flight_number', 'origin_airport_id', 'destination_airport_id'])) {
            $this->chinggis->flightChanged($flight);
        }

        if ($notify) {
            $this->announceChange($flight, $original);
        }

        return $flight;
    }

    /** A new time or aircraft, for everyone of the airline and its agencies (the bell of each app). */
    private function announceChange(Flight $flight, array $original): void
    {
        $flight->loadMissing(['origin', 'destination']);
        $time = fn ($value, ?Airport $airport) => Carbon::parse($value)->timezone($airport?->timezone ?? config('app.timezone'))->format('Y-m-d H:i');
        $lines = [];
        if ($flight->wasChanged('scheduled_departure_at')) {
            $lines[] = 'Хөөрөх: '.$time($original['scheduled_departure_at'], $flight->origin).' → '.$time($flight->scheduled_departure_at, $flight->origin);
        }
        if ($flight->wasChanged('scheduled_arrival_at')) {
            $lines[] = 'Буух: '.$time($original['scheduled_arrival_at'], $flight->destination).' → '.$time($flight->scheduled_arrival_at, $flight->destination);
        }
        if ($flight->wasChanged('aircraft_id')) {
            $aircraft = Aircraft::query()->whereIn('id', [$original['aircraft_id'], $flight->aircraft_id])->get()->keyBy('id');
            $name = fn ($id) => ($a = $aircraft->get($id)) ? "{$a->registration} ({$a->type})" : '-';
            $lines[] = 'Онгоц: '.$name($original['aircraft_id']).' → '.$name($flight->aircraft_id);
        }
        if ($lines === []) {
            return;
        }

        $date = $time($flight->scheduled_departure_at, $flight->origin);
        Announcement::create([
            'airline_id' => $flight->airline_id,
            'title' => "Хуваарь өөрчлөгдлөө: {$flight->flight_number} {$flight->route()} ".substr($date, 0, 10),
            'body' => implode("\n", $lines),
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Once the airport has checked in or boarded passengers, or taken bags, the schedule (times, aircraft, route, number,
     * type) stays as it is — unless the role may change it anyway (All flights: "edit_after_checkin").
     * Terminal and gate can always change.
     */
    public function assertScheduleEditable(Flight $flight): void
    {
        if (! $flight->exists || ! $flight->isDirty(Flight::SCHEDULE_FIELDS) || auth()->user()?->hasPermission('flights.edit_after_checkin')) {
            return;
        }

        ['passengers' => $passengers, 'bags' => $bags] = $flight->handledCounts();
        if ($passengers === 0 && $bags === 0) {
            return;
        }
        $what = implode(' and ', array_filter([
            $passengers ? "{$passengers} passenger(s) checked in or boarded" : null,
            $bags ? "{$bags} bag(s) checked" : null,
        ]));
        throw BusinessRuleException::make('flight_schedule_locked',
            "{$flight->flight_number} already has {$what}: its time, aircraft and route cannot be changed. Ask a user whose role may edit flights after check-in.",
            ['passengers' => $passengers, 'bags' => $bags]);
    }

    /** A scheduled flight with issued tickets stays scheduled: those passengers bought published fares. */
    public function assertCanBecomeCharter(Flight $flight, FlightServiceType|string|null $type): void
    {
        $type = is_string($type) ? FlightServiceType::tryFrom($type) : $type;
        if ($type !== FlightServiceType::Charter || $flight->isCharter()) {
            return;
        }

        $ticketed = $flight->segments()->whereNotNull('ticket_number')
            ->where('status', '!=', SegmentStatus::Cancelled->value)->exists();
        if ($ticketed) {
            throw BusinessRuleException::make('flight_has_tickets',
                "{$flight->flight_number} has issued tickets, so a scheduled flight cannot be changed to charter.");
        }
    }

    public function delete(Flight $flight): void
    {
        if ($flight->segments()->exists()) {
            throw BusinessRuleException::make('flight_has_passengers', 'A flight with passengers cannot be deleted; cancel it instead.');
        }

        if ($flight->outboundAllocations()->exists() || $flight->returnAllocations()->exists()) {
            throw BusinessRuleException::make('flight_has_allocations', 'Remove the agency allocations of this flight first.');
        }

        $flight->delete();
        $this->logger->log(ActivityChannel::Admin, 'flight.deleted', $flight->flight_number, $flight, $flight);
    }

    public function openCheckin(Flight $flight): Flight
    {
        $this->assertNotFinal($flight);
        if ($flight->status === FlightStatus::CheckinOpen) {
            return $flight;
        }

        return $this->transition($flight, FlightStatus::CheckinOpen, 'flight.checkin_opened', ActivityChannel::Dcs);
    }

    /**
     * Close the counter. When online check-in stays open the flight goes back to "scheduled"
     * (legacy behaviour: the counter can be re-opened later).
     */
    public function closeCheckin(Flight $flight, bool $closeOnline): Flight
    {
        if ($flight->status !== FlightStatus::CheckinOpen) {
            throw BusinessRuleException::make('checkin_not_open', 'Check-in is not open.');
        }

        return $this->transition($flight, $closeOnline ? FlightStatus::CheckinClosed : FlightStatus::Scheduled,
            'flight.checkin_closed', ActivityChannel::Dcs, ['online_closed' => $closeOnline]);
    }

    public function closeGate(Flight $flight): Flight
    {
        if (! in_array($flight->status, [FlightStatus::CheckinOpen, FlightStatus::CheckinClosed], true)) {
            throw BusinessRuleException::make('invalid_status', 'The gate can be closed only after check-in has started.');
        }

        return $this->transition($flight, FlightStatus::GateClosed, 'flight.gate_closed', ActivityChannel::Admin);
    }

    /** Record the departure times; boarded passengers become "flown". */
    public function markDeparted(Flight $flight, ?string $offBlockAt, ?string $takeoffAt, ?string $estimatedArrivalAt, ?string $reason): Flight
    {
        $this->assertNotFinal($flight);

        return DB::transaction(function () use ($flight, $offBlockAt, $takeoffAt, $estimatedArrivalAt, $reason) {
            $flight->fill([
                'off_block_at' => $offBlockAt,
                'takeoff_at' => $takeoffAt,
                'estimated_arrival_at' => $estimatedArrivalAt,
                'status_reason' => $reason,
            ]);
            $this->transition($flight, FlightStatus::Departed, 'flight.departed', ActivityChannel::Admin);

            PassengerSegment::query()->where('flight_id', $flight->id)->where('status', SegmentStatus::Boarded->value)
                ->update(['status' => SegmentStatus::Flown->value]);

            return $flight;
        });
    }

    public function cancel(Flight $flight, string $reason): Flight
    {
        $this->assertNotFinal($flight);
        $flight->status_reason = $reason;

        return $this->transition($flight, FlightStatus::Cancelled, 'flight.cancelled', ActivityChannel::Admin);
    }

    /**
     * Undo a close or a cancellation: a closed counter / gate opens check-in again, a cancelled flight goes back to scheduled.
     * A departed flight stays departed (its passengers are already flown).
     */
    public function reopen(Flight $flight): Flight
    {
        $to = match ($flight->status) {
            FlightStatus::CheckinClosed, FlightStatus::GateClosed => FlightStatus::CheckinOpen,
            FlightStatus::Cancelled => FlightStatus::Scheduled,
            default => throw BusinessRuleException::make('cannot_reopen', $flight->status === FlightStatus::Departed
                ? 'A departed flight cannot be reopened.'
                : 'Only a closed or cancelled flight can be reopened.'),
        };
        $flight->status_reason = null;

        return $this->transition($flight, $to, 'flight.reopened', ActivityChannel::Admin);
    }

    /**
     * Check-in opened by mistake: the flight goes back to "scheduled" (agencies can book again, the counter opens
     * later). Only while nobody is checked in or boarded and no bag was taken.
     */
    public function backToScheduled(Flight $flight): Flight
    {
        if (! in_array($flight->status, [FlightStatus::CheckinOpen, FlightStatus::CheckinClosed, FlightStatus::GateClosed], true)) {
            throw BusinessRuleException::make('cannot_revert', 'Only a flight whose check-in was opened or closed can go back to scheduled.');
        }
        ['passengers' => $passengers, 'bags' => $bags] = $flight->handledCounts();
        if ($passengers || $bags) {
            $what = implode(' and ', array_filter([
                $passengers ? "{$passengers} passenger(s) checked in or boarded" : null,
                $bags ? "{$bags} bag(s) checked" : null,
            ]));
            throw BusinessRuleException::make('flight_has_checkins',
                "{$flight->flight_number} already has {$what}: offload them first, or reopen check-in instead.",
                ['passengers' => $passengers, 'bags' => $bags]);
        }
        $flight->status_reason = null;

        return $this->transition($flight, FlightStatus::Scheduled, 'flight.back_to_scheduled', ActivityChannel::Admin);
    }

    public function setGate(Flight $flight, ?string $gate): Flight
    {
        return $this->update($flight, ['gate' => $gate]);
    }

    public function setEstimatedDeparture(Flight $flight, ?string $estimatedDepartureAt): Flight
    {
        return $this->update($flight, ['estimated_departure_at' => $estimatedDepartureAt]);
    }

    /** @param array<int> $userIds */
    public function setGateAgents(Flight $flight, array $userIds): Flight
    {
        $before = $flight->gateAgents()->pluck('users.id')->all();
        $flight->gateAgents()->sync($userIds);

        $this->logger->log(ActivityChannel::Admin, 'flight.gate_agents_changed', null, $flight, $flight,
            properties: ['changes' => ['gate_agents' => [$before, array_values($userIds)]]]);

        return $flight->load('gateAgents');
    }

    /**
     * @param array{online_checkin_enabled: bool, online_checkin_opens_minutes?: ?int, online_checkin_closes_minutes?: ?int,
     *              seat_assignment_profile_id?: ?int, baggage_rule_ids?: array<int>, seat_price_ids?: array<int>} $data
     */
    public function setOnlineCheckin(Flight $flight, array $data): Flight
    {
        return DB::transaction(function () use ($flight, $data) {
            $this->update($flight, collect($data)->only([
                'online_checkin_enabled', 'online_checkin_opens_minutes', 'online_checkin_closes_minutes', 'seat_assignment_profile_id',
            ])->all());

            if (array_key_exists('baggage_rule_ids', $data)) {
                $flight->baggageRules()->sync($data['baggage_rule_ids'] ?? []);
            }
            if (array_key_exists('seat_price_ids', $data)) {
                $flight->seatPrices()->sync($data['seat_price_ids'] ?? []);
            }

            return $flight->load(['baggageRules', 'seatPrices']);
        });
    }

    /**
     * Copy a service template (online check-in window, seat profile, baggage & seat products) to flights.
     *
     * @param  iterable<Flight>  $flights
     */
    public function applyTemplate(ServiceTemplate $template, iterable $flights): int
    {
        $template->loadMissing(['baggageRules', 'seatPrices']);
        $count = 0;

        foreach ($flights as $flight) {
            if ($template->aircraft_id !== null && (int) $flight->aircraft_id !== (int) $template->aircraft_id) {
                throw BusinessRuleException::make('template_other_aircraft',
                    "Template is for another aircraft than flight {$flight->flight_number}.");
            }

            // An any-aircraft template has no seat profile: the flight keeps its own
            $this->setOnlineCheckin($flight, [
                'online_checkin_enabled' => true,
                'online_checkin_opens_minutes' => $template->checkin_opens_minutes,
                'online_checkin_closes_minutes' => $template->checkin_closes_minutes,
                'baggage_rule_ids' => $template->baggageRules->pluck('id')->all(),
                'seat_price_ids' => $template->seatPrices->pluck('id')->all(),
            ] + ($template->aircraft_id === null ? [] : ['seat_assignment_profile_id' => $template->seat_assignment_profile_id]));
            $count++;
        }

        return $count;
    }

    /** @param array<string, mixed> $properties */
    private function transition(Flight $flight, FlightStatus $to, string $event, ActivityChannel $channel, array $properties = []): Flight
    {
        $from = $flight->status;
        $flight->status = $to;
        $flight->save();

        $this->logger->log($channel, $event, "{$flight->flight_number}: {$from?->value} → {$to->value}", $flight, $flight,
            properties: $properties + ['changes' => ['status' => [$from?->value, $to->value]]]);

        return $flight;
    }

    private function assertNotFinal(Flight $flight): void
    {
        if (in_array($flight->status, [FlightStatus::Departed, FlightStatus::Cancelled], true)) {
            throw BusinessRuleException::make('flight_closed', 'This flight has already departed or was cancelled.');
        }
    }
}
