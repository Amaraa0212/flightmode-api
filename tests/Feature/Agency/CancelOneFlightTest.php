<?php

namespace Tests\Feature\Agency;

use App\Enums\SegmentStatus;
use App\Models\AgencyAllocation;
use App\Models\Flight;
use App\Models\Passenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** A round trip whose outbound was flown: only the return is cancelled, the flown coupon stays. */
class CancelOneFlightTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    private Flight $back;

    private AgencyAllocation $outQuota;

    private AgencyAllocation $backQuota;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $out = $this->makeFlight(now()->addDays(2), ['service_type' => 'charter']);
        $this->back = $this->makeFlight(now()->addDays(10)->setTime(9, 0), ['flight_number' => 'TA102', 'service_type' => 'charter',
            'origin_airport_id' => $this->pqc->id, 'destination_airport_id' => $this->ubn->id]);
        $this->outQuota = $this->makeAllocation($out, 5, ['Y' => 5]);
        $this->backQuota = $this->makeAllocation($this->back, 5, ['Y' => 5]);
    }

    private function bookRoundTrip(): Passenger
    {
        $this->actingAsRole('agency-agent');
        $this->postJson('/api/v1/agency/bookings', ['allocation_id' => $this->outQuota->id, 'return_allocation_id' => $this->backQuota->id,
            'passengers' => [$this->passengerPayload(['first_name' => 'Bold'])]])->assertCreated();

        return Passenger::query()->latest('id')->firstOrFail();
    }

    private function used(AgencyAllocation $quota): int
    {
        return $this->getJson("/api/v1/agency/allocations/{$quota->id}")->assertOk()->json('data.usage.used');
    }

    public function test_the_return_is_cancelled_after_the_outbound_was_flown(): void
    {
        $passenger = $this->bookRoundTrip();
        [$outbound, $return] = $passenger->segments()->orderBy('segment_no')->get()->all();
        $outbound->update(['status' => SegmentStatus::Flown]);

        // the whole passenger cannot go: the outbound was flown
        $this->deleteJson("/api/v1/agency/passengers/{$passenger->id}")->assertStatus(422);

        $this->deleteJson("/api/v1/agency/segments/{$return->id}")->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(SegmentStatus::Flown, $outbound->fresh()->status);
        $this->assertSame(SegmentStatus::Cancelled, $return->fresh()->status);
        $this->assertNotSoftDeleted($passenger);
        $this->assertSame(0, $this->used($this->backQuota));
        $this->assertDatabaseHas('activity_logs', ['event' => 'passenger.segment_cancelled']);

        // the flown coupon cannot be cancelled, nor the return twice
        $this->deleteJson("/api/v1/agency/segments/{$outbound->id}")->assertStatus(422)->assertJsonPath('code', 'passenger_checked_in');
        $this->deleteJson("/api/v1/agency/segments/{$return->id}")->assertStatus(422)->assertJsonPath('code', 'segment_cancelled');
    }

    public function test_the_only_active_flight_is_cancelled_with_the_passenger(): void
    {
        $passenger = $this->bookRoundTrip();
        [$outbound, $return] = $passenger->segments()->orderBy('segment_no')->get()->all();
        $this->deleteJson("/api/v1/agency/segments/{$outbound->id}")->assertOk();

        $this->deleteJson("/api/v1/agency/segments/{$return->id}")->assertStatus(422)->assertJsonPath('code', 'last_segment');
        $this->assertSame(SegmentStatus::Booked, $return->fresh()->status);
    }

    public function test_the_airline_cancels_one_flight(): void
    {
        $passenger = $this->bookRoundTrip();
        $return = $passenger->segments()->where('flight_id', $this->back->id)->firstOrFail();

        $this->actingAsRole('airline-admin');
        $this->deleteJson("/api/v1/admin/segments/{$return->id}", ['reason' => 'Stays in Vietnam'])->assertOk();
        $this->assertSame(SegmentStatus::Cancelled, $return->fresh()->status);
    }
}
