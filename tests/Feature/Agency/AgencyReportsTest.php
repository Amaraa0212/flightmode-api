<?php

namespace Tests\Feature\Agency;

use App\Enums\FlightStatus;
use App\Models\Agency;
use App\Models\PassengerSegment;
use App\Services\Flight\FlightOperationsService;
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

    public function test_the_pnl_report_tells_flown_and_no_show_of_the_agencys_passengers(): void
    {
        $this->buildWorld();
        $flight = $this->makeFlight(now()->addDays(2));
        $mine = $this->makeAllocation($flight);
        $other = Agency::create(['name' => 'Other agency', 'code' => 'OTHER']);
        $other->airlines()->attach($this->airline->id, ['is_active' => true]);
        $theirs = $this->makeAllocation($flight, extra: ['agency_id' => $other->id]);
        $book = fn ($allocation, array $names) => $this->postJson('/api/v1/agency/bookings', ['allocation_id' => $allocation->id,
            'passengers' => array_map(fn ($n) => $this->passengerPayload(['first_name' => $n, 'last_name' => 'Test']), $names)])->assertCreated();
        $set = fn (string $name, string $status) => PassengerSegment::query()
            ->whereHas('passenger', fn ($q) => $q->where('first_name', strtoupper($name)))->sole()->update(['status' => $status]);

        $me = $this->actingAsRole('agency-agent');
        $book($mine, ['Seated', 'Missing']);
        Sanctum::actingAs($this->makeUser('agency-agent', ['agency_id' => $other->id]));
        $book($theirs, ['Hidden']);
        Sanctum::actingAs($me);

        // nobody was scanned at the gate: the checked-in passenger flew
        $set('Seated', 'checked_in');
        $flight->update(['status' => FlightStatus::Departed]);
        $url = "/api/v1/agency/reports/flights/{$flight->id}/reconciliation";
        $results = fn () => collect($this->getJson($url)->assertOk()->json('data.rows'))->pluck('result', 'name')->all();
        $this->assertEquals(['TEST/SEATED' => 'flown', 'TEST/MISSING' => 'no_show'], $results());

        // the gate did scan: checked in but not on board is a no-show, in the station report too
        $set('Hidden', 'flown');
        $this->assertEquals(['TEST/SEATED' => 'no_show', 'TEST/MISSING' => 'no_show'], $results());
        $this->getJson('/api/v1/agency/reports/station?from='.now()->toDateString().'&to='.now()->addDays(3)->toDateString())->assertOk()
            ->assertJsonPath('data.0.flown', 0)->assertJsonPath('data.0.no_show', 2);

        $this->get($url.'?format=xlsx')->assertOk()->assertHeader('content-disposition');
        Sanctum::actingAs($this->makeUser('agency-agent', ['agency_id' => Agency::create(['name' => 'Third', 'code' => 'THIRD'])->id]));
        $this->getJson($url)->assertForbidden();
    }

    public function test_quotas_are_found_by_departed_cancelled_and_schedule_changed(): void
    {
        $this->buildWorld();
        $upcoming = $this->makeAllocation($this->makeFlight(now()->addDays(5), ['flight_number' => 'TA201']));
        $cancelled = $this->makeAllocation($this->makeFlight(now()->addDays(6), ['flight_number' => 'TA202']));
        $retimed = $this->makeAllocation($this->makeFlight(now()->addDays(7), ['flight_number' => 'TA203']));
        $past = $this->makeAllocation($this->makeFlight(now()->addDays(8), ['flight_number' => 'TA204']));

        $this->travel(1)->minutes();
        $cancelled->outboundFlight->update(['status' => FlightStatus::Cancelled]);
        $flight = $retimed->outboundFlight->fresh();
        app(FlightOperationsService::class)->update($flight, [
            'scheduled_departure_at' => $flight->scheduled_departure_at->copy()->addHour(),
            'scheduled_arrival_at' => $flight->scheduled_arrival_at->copy()->addHour(),
        ]);
        // far back: no limit on how old a departed quota may be
        $past->outboundFlight->update(['scheduled_departure_at' => now()->subMonths(5), 'status' => FlightStatus::Departed]);

        $this->actingAsRole('agency-agent');
        $ids = fn (string $query) => collect($this->getJson('/api/v1/agency/allocations?'.$query)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$upcoming->id, $cancelled->id, $retimed->id], $ids(''));
        $this->assertSame([$past->id], $ids('status=past'));
        $this->assertSame([$cancelled->id], $ids('status=cancelled'));
        $this->assertSame([$retimed->id], $ids('status=changed'));
        $this->assertSame([$retimed->id, $cancelled->id, $upcoming->id], $ids('sort=desc'));
        $this->assertSame([$cancelled->id], $ids('search=TA202'));
        $this->assertCount(3, $ids('search=ubn-pqc'));
        $this->assertSame([], $ids('search=TA999'));
    }
}
