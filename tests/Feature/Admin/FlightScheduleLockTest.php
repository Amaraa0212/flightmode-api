<?php

namespace Tests\Feature\Admin;

use App\Enums\BookingSource;
use App\Models\CheckedBaggage;
use App\Models\Flight;
use App\Models\PassengerSegment;
use App\Models\Permission;
use App\Models\Role;
use App\Services\Booking\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** Once passengers are checked in or boarded, or bags are checked, the flight keeps its schedule unless the role may change it. */
class FlightScheduleLockTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    private Flight $flight;

    private PassengerSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->flight = $this->makeFlight(now()->addDays(2)->setTime(8, 0));
        $booking = app(BookingService::class)->create(
            ['flight_ids' => [$this->flight->id], 'passengers' => [$this->passengerPayload()]],
            $this->makeUser('system-admin'), BookingSource::Admin,
        );
        $this->segment = $booking->passengers->first()->segments()->firstOrFail();
    }

    private function moveOneHour()
    {
        return $this->putJson("/api/v1/admin/flights/{$this->flight->id}", [
            'scheduled_departure_at' => $this->flight->scheduled_departure_at->copy()->addHour()->toIso8601String(),
            'scheduled_arrival_at' => $this->flight->scheduled_arrival_at->copy()->addHour()->toIso8601String(),
        ]);
    }

    public function test_booked_passengers_do_not_lock_the_schedule(): void
    {
        $this->actingAsRole('airline-admin');
        $this->getJson('/api/v1/admin/flights?from='.today()->toDateString().'&to='.today()->addWeek()->toDateString())
            ->assertOk()->assertJsonPath('data.0.schedule_locked', false);

        $this->moveOneHour()->assertOk();
        $this->assertTrue($this->flight->fresh()->scheduled_departure_at->eq($this->flight->scheduled_departure_at->copy()->addHour()));
    }

    public function test_checked_in_or_boarded_passengers_lock_the_time_aircraft_and_route(): void
    {
        foreach (['checked_in', 'boarded'] as $status) {
            $this->segment->update(['status' => $status]);
            $this->actingAsRole('airline-admin');

            $this->moveOneHour()->assertStatus(422)->assertJsonFragment(['code' => 'flight_schedule_locked']);
            $this->putJson("/api/v1/admin/flights/{$this->flight->id}", ['flight_number' => 'TA999'])->assertStatus(422);
        }
        $this->getJson("/api/v1/admin/flights/{$this->flight->id}")->assertOk()
            ->assertJsonPath('data.schedule_locked', true)->assertJsonPath('data.handled.passengers', 1);

        // terminal and gate still change
        $this->putJson("/api/v1/admin/flights/{$this->flight->id}", ['gate' => '5', 'terminal' => 'T2'])->assertOk();
        $this->assertSame('5', $this->flight->fresh()->gate);
    }

    public function test_checked_bags_lock_the_schedule(): void
    {
        CheckedBaggage::create(['flight_id' => $this->flight->id, 'passenger_segment_id' => $this->segment->id, 'pieces' => 1, 'weight_kg' => 20]);
        $this->actingAsRole('airline-admin');

        $this->moveOneHour()->assertStatus(422)->assertJsonPath('context.bags', 1);
    }

    public function test_a_role_with_edit_after_checkin_may_still_change_it(): void
    {
        $this->segment->update(['status' => 'checked_in']);
        Role::query()->where('slug', 'airline-admin')->firstOrFail()->permissions()
            ->attach(Permission::query()->where('key', 'flights.edit_after_checkin')->value('id'));
        $this->actingAsRole('airline-admin');

        $this->moveOneHour()->assertOk();
    }

    public function test_saving_the_series_again_keeps_a_handled_flight(): void
    {
        $this->actingAsRole('airline-admin');
        $day = today()->addDays(4);
        $series = fn (string $departure, string $arrival) => [
            'aircraft_id' => $this->aircraft->id, 'flight_number' => 'TA555', 'origin_airport_id' => $this->ubn->id,
            'destination_airport_id' => $this->pqc->id, 'period_start' => $day->toDateString(), 'period_end' => $day->toDateString(),
            'days_of_week' => [$day->dayOfWeekIso], 'departure_time' => $departure, 'arrival_time' => $arrival,
        ];
        $id = $this->postJson('/api/v1/admin/flight-series', $series('09:30', '14:00'))->assertCreated()->json('data.id');
        $flight = Flight::query()->where('flight_series_id', $id)->firstOrFail();
        $booking = app(BookingService::class)->create(
            ['flight_ids' => [$flight->id], 'passengers' => [$this->passengerPayload()]],
            $this->makeUser('system-admin'), BookingSource::Admin,
        );
        $booking->passengers->first()->segments()->firstOrFail()->update(['status' => 'checked_in']);
        $before = $flight->fresh()->scheduled_departure_at;

        $this->putJson("/api/v1/admin/flight-series/{$id}", $series('11:00', '15:30'))->assertOk();

        $this->assertTrue($flight->fresh()->scheduled_departure_at->eq($before));
    }

    public function test_check_in_opened_by_mistake_goes_back_to_scheduled(): void
    {
        $status = fn (string $action) => $this->postJson("/api/v1/admin/flights/{$this->flight->id}/status", ['action' => $action]);
        $this->actingAsRole('airline-staff');
        $status('open_checkin')->assertOk();
        // airline staff may open, not revert
        $status('back_to_scheduled')->assertForbidden();

        $this->actingAsRole('airline-admin');
        $status('back_to_scheduled')->assertOk()->assertJsonPath('data.status', 'scheduled');
        $status('back_to_scheduled')->assertStatus(422);

        // closed as well, while nobody is checked in
        $this->flight->update(['status' => 'checkin_closed']);
        $status('back_to_scheduled')->assertOk();

        $this->flight->update(['status' => 'checkin_open']);
        $this->segment->update(['status' => 'checked_in']);
        $status('back_to_scheduled')->assertStatus(422)->assertJsonFragment(['code' => 'flight_has_checkins']);
        $this->assertSame('checkin_open', $this->flight->fresh()->status->value);
    }
}
