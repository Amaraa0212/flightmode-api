<?php

namespace Tests\Feature\Agency;

use App\Models\Airport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

class AllocationListTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    public function test_allocations_of_a_deleted_flight_are_left_out_of_the_lists(): void
    {
        $kept = $this->makeAllocation($this->makeFlight(now()->subDays(2)));
        $gone = $this->makeAllocation($this->makeFlight(now()->subDays(3)));
        $gone->outboundFlight->delete();

        $this->actingAsRole('airline-admin');
        $ids = collect($this->getJson('/api/v1/admin/allocations?active=0')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($kept->id, $ids);
        $this->assertNotContains($gone->id, $ids);

        $this->actingAsRole('agency-agent');
        $ids = collect($this->getJson('/api/v1/agency/allocations?status=past')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($kept->id, $ids);
        $this->assertNotContains($gone->id, $ids);
    }

    public function test_quotas_by_period_and_route(): void
    {
        $otk = Airport::create(['iata_code' => 'OTK', 'name' => 'Khanbumbat', 'city' => 'Khanbogd',
            'country_id' => $this->ubn->country_id, 'timezone' => 'Asia/Ulaanbaatar']);
        $soon = $this->makeAllocation($this->makeFlight(now()->addDays(3)));
        $later = $this->makeAllocation($this->makeFlight(now()->addDays(20)));
        $far = $this->makeAllocation($this->makeFlight(now()->addDays(60)));
        $mine = $this->makeAllocation($this->makeFlight(now()->addDays(4), ['destination_airport_id' => $otk->id]));
        $flown = $this->makeAllocation($this->makeFlight(now()->subDays(5)));
        $longAgo = $this->makeAllocation($this->makeFlight(now()->subDays(40)));
        $this->actingAsRole('agency-agent');
        $ids = fn (string $query) => collect($this->getJson("/api/v1/agency/allocations?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$soon->id, $mine->id], $ids('period=week'));
        $this->assertSame([$soon->id, $later->id, $mine->id], $ids('period=month'));
        $this->assertSame([$soon->id, $later->id, $far->id, $mine->id], $ids('period=all'));
        // no period (the partner API): everything, as before
        $this->assertSame([$soon->id, $later->id, $far->id, $mine->id], $ids(''));
        $this->assertSame([$flown->id], $ids('status=past&period=week'));
        $this->assertSame([$flown->id, $longAgo->id], $ids('status=past&period=all'));

        $route = 'UBN-OTK';
        $this->assertSame([$mine->id], $ids("period=all&route={$route}"));
        $this->assertSame([$soon->id, $mine->id], $ids('period=week&route[]=UBN-OTK&route[]='.$soon->outboundFlight->origin->iata_code.'-'.$soon->outboundFlight->destination->iata_code));

        $routes = $this->getJson('/api/v1/agency/allocations/routes')->assertOk()->json('data');
        $this->assertContains('UBN-OTK', $routes);
        $this->assertSame($routes, array_values(array_unique($routes)));
    }
}
