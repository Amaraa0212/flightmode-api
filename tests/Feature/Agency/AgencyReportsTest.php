<?php

namespace Tests\Feature\Agency;

use App\Enums\FlightStatus;
use App\Models\Agency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** Agency portal reports: the quota flights' PNL and station report with only the agency's own passengers. */
class AgencyReportsTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    public function test_pnl_and_station_report_show_only_the_agencys_passengers(): void
    {
        $this->buildWorld();
        $flight = $this->makeFlight(now()->addDays(2));
        $mine = $this->makeAllocation($flight);
        $other = Agency::create(['name' => 'Other agency', 'code' => 'OTHER']);
        $other->airlines()->attach($this->airline->id, ['is_active' => true]);
        $theirs = $this->makeAllocation($flight, extra: ['agency_id' => $other->id]);

        $me = $this->actingAsRole('agency-agent');
        $this->postJson('/api/v1/agency/bookings', ['allocation_id' => $mine->id, 'passengers' => [
            $this->passengerPayload(['first_name' => 'Mine', 'last_name' => 'Traveller']),
        ]])->assertCreated();
        Sanctum::actingAs($this->makeUser('agency-agent', ['agency_id' => $other->id]));
        $this->postJson('/api/v1/agency/bookings', ['allocation_id' => $theirs->id, 'passengers' => [
            $this->passengerPayload(['first_name' => 'Hidden', 'last_name' => 'Person']),
        ]])->assertCreated();
        Sanctum::actingAs($me);

        $this->getJson('/api/v1/agency/reports/flights')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $flight->id)->assertJsonPath('data.0.passengers', 1);

        $pnl = $this->get("/api/v1/agency/reports/flights/{$flight->id}/pnl")->assertOk()->getContent();
        $this->assertStringContainsString('TRAVELLER/MINE', $pnl);
        $this->assertStringNotContainsString('PERSON', $pnl);

        // departed: the station report counts the agency's passenger only
        $flight->update(['status' => FlightStatus::Departed, 'scheduled_departure_at' => now()->subHour()]);
        $this->getJson('/api/v1/agency/reports/station?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.booked', 1)->assertJsonPath('data.0.no_show', 1);
    }

    public function test_a_flight_without_the_agencys_quota_is_refused(): void
    {
        $this->buildWorld();
        $flight = $this->makeFlight();
        $this->actingAsRole('agency-agent');

        $this->get("/api/v1/agency/reports/flights/{$flight->id}/pnl", ['Accept' => 'application/json'])->assertForbidden();
    }
}
