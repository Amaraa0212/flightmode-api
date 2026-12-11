<?php

namespace Tests\Feature\Agency;

use App\Models\Agency;
use App\Models\AgencyAllocation;
use App\Models\Passenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** An airline makes an agency inactive (Agents permission): its quotas stay visible, nothing can be booked on them. */
class InactiveAgencyTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    private AgencyAllocation $allocation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->allocation = $this->makeAllocation($this->makeFlight(now()->addDays(10), ['service_type' => 'charter']));
    }

    private function setActive(bool $active): void
    {
        $before = auth()->user();
        $this->actingAsRole('airline-admin');
        $this->putJson("/api/v1/admin/airlines/{$this->airline->id}/agencies/{$this->agency->id}", ['is_active' => $active])->assertOk();
        if ($before) {
            Sanctum::actingAs($before);
        }
    }

    private function book(array $passengers = [[]])
    {
        return $this->postJson('/api/v1/agency/bookings', [
            'allocation_id' => $this->allocation->id,
            'passengers' => array_map(fn ($p) => $this->passengerPayload($p), $passengers),
        ]);
    }

    public function test_an_inactive_agency_sees_its_quota_but_cannot_book_on_it(): void
    {
        $this->actingAsRole('agency-agent');
        $this->getJson('/api/v1/agency/allocations')->assertOk()->assertJsonPath('data.0.agency_active', true);
        $bookingId = $this->book()->assertCreated()->json('data.id');
        $passenger = Passenger::query()->where('booking_id', $bookingId)->sole();
        $holdId = $this->postJson('/api/v1/agency/holds', ['allocation_id' => $this->allocation->id, 'cabin_class' => 'Y', 'seats' => 2])
            ->assertCreated()->json('data.id');

        $this->setActive(false);

        $this->getJson('/api/v1/agency/allocations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.agency_active', false);
        $this->getJson('/api/v1/agency/holds')->assertOk()->assertJsonPath('data.0.agency_active', false);
        $this->getJson("/api/v1/agency/allocations/{$this->allocation->id}/passengers")->assertOk()->assertJsonCount(1, 'data');

        $other = ['first_name' => 'Second', 'document_number' => 'E7654321'];
        $this->book([$other])->assertForbidden()->assertJsonPath('code', 'agency_inactive');
        $this->postJson("/api/v1/agency/bookings/{$bookingId}/passengers", ['passengers' => [$this->passengerPayload($other)]])
            ->assertForbidden()->assertJsonPath('code', 'agency_inactive');
        $this->putJson("/api/v1/agency/passengers/{$passenger->id}", $this->passengerPayload(['first_name' => 'Changed']))
            ->assertForbidden()->assertJsonPath('code', 'agency_inactive');
        $this->postJson('/api/v1/agency/holds', ['allocation_id' => $this->allocation->id, 'cabin_class' => 'Y', 'seats' => 1])
            ->assertForbidden()->assertJsonPath('code', 'agency_inactive');
        $this->assertSame(1, Passenger::query()->count());

        // giving seats back stays possible
        $this->deleteJson("/api/v1/agency/holds/{$holdId}")->assertOk();
        $this->deleteJson("/api/v1/agency/passengers/{$passenger->id}")->assertOk();

        $this->setActive(true);
        $this->book([$other])->assertCreated();
    }

    public function test_another_airlines_contract_does_not_matter_but_the_agencys_own_status_does(): void
    {
        $this->agency->update(['is_active' => false]);
        $this->actingAsRole('agency-agent');
        $this->book()->assertForbidden()->assertJsonPath('code', 'agency_inactive');
    }

    public function test_the_airline_sees_who_is_inactive_and_gives_it_no_more_seats(): void
    {
        $active = Agency::create(['name' => 'Active agency', 'code' => 'ACTV']);
        $active->airlines()->attach($this->airline->id, ['is_active' => true]);
        $this->setActive(false);
        $this->actingAsRole('airline-admin');
        $flightId = $this->allocation->outbound_flight_id;

        $this->getJson('/api/v1/admin/allocations')->assertOk()->assertJsonPath('data.0.agency_active', false);
        $this->getJson("/api/v1/admin/flights/{$flightId}/allocations-overview")->assertOk()->assertJsonPath('data.allocations.0.agency_active', false);
        $this->getJson("/api/v1/admin/flights/{$flightId}/inventory")->assertOk()->assertJsonPath('data.agencies.0.agency_active', false);

        $row = fn (int $seats) => ['allocation_id' => $this->allocation->id, 'agency_id' => $this->agency->id, 'mode' => 'fixed', 'seats' => $seats, 'cabins' => ['Y' => $seats]];
        $new = ['agency_id' => $active->id, 'mode' => 'fixed', 'seats' => 3, 'cabins' => ['Y' => 3]];
        $url = "/api/v1/admin/flights/{$flightId}/allocations/distribute";

        // the flight can still be handed out to others with the inactive agency on it, and its seats taken back
        $this->postJson($url, ['rows' => [$row(10), $new]])->assertSuccessful();
        $this->postJson($url, ['rows' => [$row(4)]])->assertSuccessful();
        $this->assertSame(4, $this->allocation->refresh()->seats);
        $this->postJson($url, ['rows' => [$row(6)]])->assertStatus(422)->assertJsonPath('code', 'agency_not_contracted');

        // a new quota is refused
        $flight = $this->makeFlight(now()->addDays(20), ['flight_number' => 'TA777', 'service_type' => 'charter']);
        $this->postJson("/api/v1/admin/flights/{$flight->id}/allocations/distribute", ['rows' => [['allocation_id' => null] + $row(5)]])
            ->assertStatus(422)->assertJsonPath('code', 'agency_not_contracted');
    }
}
