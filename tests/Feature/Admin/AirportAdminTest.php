<?php

namespace Tests\Feature\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** A station's administrator adds its own users, and station users see only flights departing from their station. */
class AirportAdminTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    public function test_airport_admin_creates_station_users_of_its_own_station_only(): void
    {
        $this->actingAsRole('airport-admin');
        $station = Role::query()->where('slug', 'station-agent')->value('id');
        $airline = Role::query()->where('slug', 'airline-staff')->value('id');

        $roles = collect($this->getJson('/api/v1/admin/users/role-options')->assertOk()->json('data'));
        $this->assertSame(['airport'], $roles->pluck('scope')->unique()->values()->all());

        // the station and ground-handler airline are forced, whatever the form sends
        $this->postJson('/api/v1/admin/users', ['name' => 'Agent', 'email' => 'agent@ubn.mn', 'password' => 'secret123',
            'role_id' => $station, 'airport_id' => $this->pqc->id])->assertCreated();
        $created = User::query()->where('email', 'agent@ubn.mn')->firstOrFail();
        $this->assertSame($this->ubn->id, (int) $created->airport_id);
        $this->assertSame($this->airline->id, (int) $created->airline_id);

        $this->postJson('/api/v1/admin/users', ['name' => 'Staff', 'email' => 'staff@ubn.mn', 'password' => 'secret123',
            'role_id' => $airline])->assertForbidden();

        // other stations' and airline staff are not listed
        $this->makeUser('station-agent', ['email' => 'pqc@test.mn', 'airport_id' => $this->pqc->id]);
        $this->makeUser('airline-staff', ['email' => 'office@test.mn']);
        $emails = collect($this->getJson('/api/v1/admin/users')->assertOk()->json('data'))->pluck('email');
        $this->assertContains('agent@ubn.mn', $emails);
        $this->assertNotContains('pqc@test.mn', $emails);
        $this->assertNotContains('office@test.mn', $emails);
    }

    public function test_station_users_see_only_flights_departing_from_their_station(): void
    {
        $outbound = $this->makeFlight(null, ['flight_number' => 'TA101']);
        $inbound = $this->makeFlight(null, ['flight_number' => 'TA102', 'origin_airport_id' => $this->pqc->id, 'destination_airport_id' => $this->ubn->id]);

        foreach (['airport-admin', 'station-agent'] as $role) {
            $this->actingAsRole($role);
            $dcs = collect($this->getJson('/api/v1/dcs/flights?per_page=100')->assertOk()->json('data'))->pluck('id');
            $this->assertContains($outbound->id, $dcs);
            $this->assertNotContains($inbound->id, $dcs);

            $admin = collect($this->getJson('/api/v1/admin/flights?per_page=100')->assertOk()->json('data'))->pluck('id');
            $this->assertContains($outbound->id, $admin);
            $this->assertNotContains($inbound->id, $admin);

            $this->getJson("/api/v1/dcs/flights/{$inbound->id}")->assertForbidden();
        }
    }

    public function test_station_users_without_an_airline_can_be_put_on_the_gate(): void
    {
        $flight = $this->makeFlight();
        $station = $this->makeUser('station-agent', ['airline_id' => null, 'name' => 'Station agent']);
        $elsewhere = $this->makeUser('station-agent', ['airline_id' => null, 'airport_id' => $this->pqc->id, 'name' => 'Other station']);
        $this->actingAsRole('airline-staff');

        $names = collect($this->getJson("/api/v1/admin/flights/{$flight->id}/gate-agents/candidates")->assertOk()->json('data'))->pluck('name');
        $this->assertContains($station->name, $names);
        $this->assertNotContains($elsewhere->name, $names);

        $this->putJson("/api/v1/admin/flights/{$flight->id}/gate-agents", ['user_ids' => [$station->id]])->assertOk();
    }

    public function test_a_station_user_picks_gate_agents_from_its_station_only(): void
    {
        $flight = $this->makeFlight();
        $station = $this->makeUser('station-agent', ['airline_id' => null, 'name' => 'Station agent']);
        $airlineStaff = $this->makeUser('airline-staff', ['name' => 'Airline staff']);
        $flight->gateAgents()->attach($airlineStaff->id);
        $this->actingAsRole('airport-admin');

        $names = collect($this->getJson("/api/v1/admin/flights/{$flight->id}/gate-agents/candidates")->assertOk()->json('data'))->pluck('name');
        $this->assertContains($station->name, $names);
        $this->assertNotContains($airlineStaff->name, $names);

        // the airline staff already on the gate may stay; no new airline staff can be added
        $this->putJson("/api/v1/admin/flights/{$flight->id}/gate-agents", ['user_ids' => [$airlineStaff->id, $station->id]])->assertOk();
        $other = $this->makeUser('airline-staff');
        $this->putJson("/api/v1/admin/flights/{$flight->id}/gate-agents", ['user_ids' => [$other->id]])->assertUnprocessable();
    }
}
