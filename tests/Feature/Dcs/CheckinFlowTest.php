<?php

namespace Tests\Feature\Dcs;

use App\Enums\BookingSource;
use App\Enums\RoleScope;
use App\Enums\SegmentStatus;
use App\Models\Airline;
use App\Models\BaggageRule;
use App\Models\Flight;
use App\Models\PassengerSegment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Booking\BookingService;
use App\Services\Flight\FlightStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsFlightData;
use Tests\TestCase;

/** Counter check-in → baggage → boarding pass → gate boarding → departure. */
class CheckinFlowTest extends TestCase
{
    use BuildsFlightData, RefreshDatabase;

    private Flight $flight;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->flight = $this->makeFlight(now()->addHours(3));
    }

    private function book(array $pax = []): PassengerSegment
    {
        $booking = app(BookingService::class)->create(
            ['flight_ids' => [$this->flight->id], 'passengers' => [$this->passengerPayload($pax)]],
            $this->makeUser('system-admin'), BookingSource::Admin,
        );

        return $booking->passengers->first()->segments()->firstOrFail();
    }

    public function test_counter_must_be_opened_before_check_in(): void
    {
        $segment = $this->book();
        $this->actingAsRole('station-agent');

        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in")
            ->assertStatus(422)->assertJsonPath('code', 'checkin_not_started');
    }

    public function test_check_in_assigns_seat_and_seat_can_be_changed(): void
    {
        $segment = $this->book();
        $other = $this->book();
        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();

        $seat = $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in")->assertOk()->json('data.seat_number');
        $this->assertNotNull($seat);
        $this->assertSame(SegmentStatus::CheckedIn, $segment->fresh()->status);

        // Nobody can take someone else's seat
        $this->postJson("/api/v1/dcs/segments/{$other->id}/check-in", ['seat_number' => $seat])
            ->assertStatus(422)->assertJsonPath('code', 'seat_not_available');

        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '10F'])
            ->assertOk()->assertJsonPath('data.seat_number', '10F');

        // The counter may move a passenger to another cabin (upgrade); the segment follows the seat
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '1A'])
            ->assertOk()->assertJsonPath('data.cabin_class', 'C');

        $this->deleteJson("/api/v1/dcs/segments/{$segment->id}/check-in")->assertOk();
        $this->assertNull($segment->fresh()->seat_number);
        $this->assertSame(SegmentStatus::Booked, $segment->fresh()->status);
    }

    public function test_a_seat_in_a_lower_cabin_than_the_ticket_needs_a_confirm(): void
    {
        $segment = $this->book(['cabin_class' => 'C']);
        $held = $this->book(['cabin_class' => 'C']);
        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();

        // a C ticket on a Y seat: asked first, nothing changes
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '10F'])
            ->assertStatus(422)->assertJsonPath('code', 'seat_downgrade')
            ->assertJsonPath('context.ticketed_cabin', 'C')->assertJsonPath('context.seat_cabin', 'Y');
        $this->assertSame(SegmentStatus::Booked, $segment->fresh()->status);

        // confirmed: seated in Y, the ticket stays C
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '10F', 'confirm_downgrade' => true])
            ->assertOk()->assertJsonPath('data.cabin_class', 'Y')->assertJsonPath('data.ticketed_cabin_class', 'C');

        // still a downgrade for the next Y seat; back in C needs no confirm
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '10E'])
            ->assertStatus(422)->assertJsonPath('code', 'seat_downgrade');
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '1A'])
            ->assertOk()->assertJsonPath('data.cabin_class', 'C');

        // holding a seat asks the same
        $this->putJson("/api/v1/dcs/segments/{$held->id}/seat", ['seat_number' => '9A'])
            ->assertStatus(422)->assertJsonPath('code', 'seat_downgrade');
        $this->putJson("/api/v1/dcs/segments/{$held->id}/seat", ['seat_number' => '9A', 'confirm_downgrade' => true])
            ->assertOk()->assertJsonPath('data.seat_number', '9A');
        $this->assertSame('C', $held->fresh()->ticketed_cabin_class->value);
    }

    public function test_a_seat_is_held_without_check_in_and_the_check_in_takes_it(): void
    {
        $segment = $this->book();
        $other = $this->book();
        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();

        $this->putJson("/api/v1/dcs/segments/{$segment->id}/seat", ['seat_number' => '7c'])
            ->assertOk()->assertJsonPath('data.seat_number', '7C')->assertJsonPath('data.status', 'booked');
        $this->assertSame(SegmentStatus::Booked, $segment->fresh()->status);

        // the held seat is taken for everybody else, and shows on the seat map with the passenger
        $this->putJson("/api/v1/dcs/segments/{$other->id}/seat", ['seat_number' => '7C'])
            ->assertStatus(422)->assertJsonPath('code', 'seat_not_available');
        $seat = collect($this->getJson("/api/v1/dcs/flights/{$this->flight->id}/seat-map")->json('data.seats'))->firstWhere('seat_number', '7C');
        $this->assertSame('occupied', $seat['state']);

        // a new click moves the hold; Enter (check-in without a seat) keeps the held one
        $this->putJson("/api/v1/dcs/segments/{$segment->id}/seat", ['seat_number' => '8D'])->assertOk();
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in")->assertOk()
            ->assertJsonPath('data.seat_number', '8D')->assertJsonPath('data.status', 'checked_in');

        // checked-in passengers change seat through the check-in, not the hold
        $this->putJson("/api/v1/dcs/segments/{$segment->id}/seat", ['seat_number' => '9A'])
            ->assertStatus(422)->assertJsonPath('code', 'segment_not_booked');

        $this->putJson("/api/v1/dcs/segments/{$other->id}/seat", ['seat_number' => '9A'])->assertOk();
        $this->putJson("/api/v1/dcs/segments/{$other->id}/seat", ['seat_number' => null])->assertOk()
            ->assertJsonPath('data.seat_number', null);
        $this->assertDatabaseHas('activity_logs', ['event' => 'passenger.seat_reserved']);
    }

    public function test_checking_in_one_of_a_group_checks_in_the_members_with_held_seats(): void
    {
        // one PNR of three: two get seats held, the third has none
        $booking = app(BookingService::class)->create(['flight_ids' => [$this->flight->id], 'passengers' => [
            $this->passengerPayload(['first_name' => 'Anu']), $this->passengerPayload(['first_name' => 'Bat']),
            $this->passengerPayload(['first_name' => 'Tuya']),
        ]], $this->makeUser('system-admin'), BookingSource::Admin);
        [$anu, $bat, $tuya] = $booking->passengers->sortBy('id')->map(fn ($p) => $p->segments()->firstOrFail())->values()->all();
        // a passenger of another PNR put in a group with Anu by the agent, seat held too
        $other = $this->book(['first_name' => 'Saraa']);
        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();
        $this->putJson("/api/v1/dcs/segments/{$anu->id}/seat", ['seat_number' => '7A'])->assertOk();
        $this->putJson("/api/v1/dcs/segments/{$bat->id}/seat", ['seat_number' => '7B'])->assertOk();

        $response = $this->postJson("/api/v1/dcs/segments/{$anu->id}/check-in")->assertOk()
            ->assertJsonPath('data.seat_number', '7A')->assertJsonPath('data.group_checked_in', [$bat->id]);
        $this->assertStringContainsString('7B', $response->json('message'));
        $this->assertSame(SegmentStatus::CheckedIn, $bat->fresh()->status);
        $this->assertSame('7B', $bat->fresh()->seat_number);
        // no seat held: stays to be checked in on its own
        $this->assertSame(SegmentStatus::Booked, $tuya->fresh()->status);
        $this->assertSame($anu->fresh()->checkin_group_id, $tuya->fresh()->checkin_group_id);

        // a group made at the counter: the held member comes along too
        $this->putJson("/api/v1/dcs/segments/{$tuya->id}/seat", ['seat_number' => '8A'])->assertOk();
        $this->putJson("/api/v1/dcs/segments/{$other->id}/seat", ['seat_number' => '8B'])->assertOk();
        $this->deleteJson("/api/v1/dcs/segments/{$tuya->id}/group")->assertOk();
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/groups", ['segment_ids' => [$tuya->id, $other->id]])->assertCreated();
        $this->postJson("/api/v1/dcs/segments/{$other->id}/check-in")->assertOk()->assertJsonPath('data.group_checked_in', [$tuya->id]);
        $this->assertSame(SegmentStatus::CheckedIn, $tuya->fresh()->status);

        // a seat change of a checked-in passenger moves only them
        $this->postJson("/api/v1/dcs/segments/{$anu->id}/check-in", ['seat_number' => '9A'])->assertOk()->assertJsonPath('data.group_checked_in', []);
    }

    public function test_baggage_tags_boarding_pass_and_gate_boarding(): void
    {
        $segment = $this->book(['first_name' => 'Sara', 'last_name' => 'Bold']);
        $rule = BaggageRule::create(['airline_id' => $this->airline->id, 'name' => '1PC 23KG', 'type' => 'piece',
            'pieces' => 1, 'weight_kg' => 23, 'max_quantity' => 1]);
        $this->flight->baggageRules()->attach($rule->id);

        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/check-in", ['seat_number' => '3A'])->assertOk();

        $this->getJson("/api/v1/dcs/segments/{$segment->id}/baggage-rules")->assertOk()
            ->assertJsonPath('data.rules.0.id', $rule->id);

        $tags = $this->postJson("/api/v1/dcs/segments/{$segment->id}/baggage", [
            'baggage_rule_id' => $rule->id, 'pieces' => 1, 'weight_kg' => 20,
        ])->assertCreated()->json('data.tags');
        $this->assertCount(1, $tags);
        $this->assertMatchesRegularExpression('/^1123\d{3}001$/', $tags[0]['tag_number']);
        $this->getJson("/api/v1/dcs/baggage-tags/{$tags[0]['id']}")->assertOk()
            ->assertJsonPath('data.is_crew', false)
            ->assertJsonPath('data.passenger_title', 'MR')
            ->assertJsonPath('data.piece', '1/1');

        // a piece over the rule's free pieces is an excess piece (free here: the flight has no EBAG rule)
        $this->postJson("/api/v1/dcs/segments/{$segment->id}/baggage", [
            'baggage_rule_id' => $rule->id, 'pieces' => 1, 'weight_kg' => 10,
        ])->assertCreated()->assertJsonPath('data.excess_pieces', 1)->assertJsonPath('data.excess_price', '0.00');

        $crew = $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/crew-baggage", ['pieces' => 2, 'weight_kg' => 30])
            ->assertCreated()->json('data.tags');
        $this->assertStringStartsWith('1123999', $crew[0]['tag_number']);

        $pass = $this->getJson("/api/v1/dcs/segments/{$segment->id}/boarding-pass")->assertOk()->json('data');
        $this->assertSame('3A', $pass['seat_number']);
        $this->assertSame(2, $pass['baggage']['pieces']);
        $this->assertCount(2, $pass['bag_tags']);
        $this->assertMatchesRegularExpression('/^\d{10}$/', $pass['bag_tags'][0]);
        $this->assertStringStartsWith('M1BOLD/SARA', $pass['barcode']);
        $this->assertStringEndsWith(' 3A '.$segment->id, $pass['barcode']);

        // Gate: only assigned agents
        $gate = $this->actingAsRole('gate-agent');
        $this->postJson("/api/v1/gate/flights/{$this->flight->id}/board", ['barcode' => $pass['barcode']])->assertForbidden();
        $this->flight->gateAgents()->attach($gate->id);

        $this->postJson("/api/v1/gate/flights/{$this->flight->id}/board", ['barcode' => $pass['barcode']])->assertOk();
        $this->assertSame(SegmentStatus::Boarded, $segment->fresh()->status);

        $this->getJson("/api/v1/gate/flights/{$this->flight->id}/passengers?state=boarded")->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("/api/v1/gate/segments/{$segment->id}/offload", ['type' => 'medical', 'reason' => 'Sick'])->assertOk();
        $this->assertSame(SegmentStatus::CheckedIn, $segment->fresh()->status);
        $this->assertSame('medical', $segment->fresh()->offload_type);
    }

    public function test_a_removed_bag_stays_in_the_dcs_lists_but_is_not_counted(): void
    {
        $segment = $this->book();
        $rule = BaggageRule::create(['airline_id' => $this->airline->id, 'name' => '1PC 23KG', 'type' => 'piece',
            'pieces' => 1, 'weight_kg' => 23, 'max_quantity' => 1]);
        $this->flight->baggageRules()->attach($rule->id);
        $agent = $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();
        $url = "/api/v1/dcs/segments/{$segment->id}/baggage";
        $bag = $this->postJson($url, ['baggage_rule_id' => $rule->id, 'pieces' => 1, 'weight_kg' => 20])->assertCreated()->json('data');

        $this->deleteJson("/api/v1/dcs/baggage/{$bag['id']}")->assertOk();
        $this->assertSoftDeleted('checked_baggage', ['id' => $bag['id'], 'deleted_by' => $agent->id]);

        $list = "/api/v1/dcs/flights/{$this->flight->id}/baggage";
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $removed = $this->getJson("{$list}?with_removed=1")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.removed_by', $agent->name)
            ->assertJsonPath('data.0.tags.0.tag_number', $bag['tags'][0]['tag_number'])->json('data.0');
        $this->assertNotNull($removed['removed_at']);
        $this->getJson("/api/v1/dcs/segments/{$segment->id}/baggage-rules")->assertOk()
            ->assertJsonCount(0, 'data.accepted')->assertJsonPath('data.removed.0.id', $bag['id']);

        // not counted, not printed, not removed twice; the free piece is available again under a new tag number
        $this->assertSame(0, app(FlightStatistics::class)->baggage($this->flight)['pieces']);
        $this->getJson("/api/v1/dcs/baggage-tags/{$bag['tags'][0]['id']}")->assertStatus(422)->assertJsonPath('code', 'baggage_removed');
        $this->deleteJson("/api/v1/dcs/baggage/{$bag['id']}")->assertNotFound();
        $again = $this->postJson($url, ['baggage_rule_id' => $rule->id, 'pieces' => 1, 'weight_kg' => 18])->assertCreated()
            ->assertJsonPath('data.excess_pieces', 0)->json('data');
        $this->assertNotSame($bag['tags'][0]['tag_number'], $again['tags'][0]['tag_number']);
    }

    public function test_gate_view_all_permission_reads_the_airlines_flights_but_cannot_board_or_offload(): void
    {
        $this->flight->update(['scheduled_departure_at' => now()->addHours(3)]);
        $other = Airline::create(['name' => 'Other Air', 'iata_code' => 'OT', 'numeric_code' => '456']);
        $foreign = $this->makeFlight(now()->addHours(3), ['airline_id' => $other->id, 'flight_number' => 'OT1']);

        $this->actingAsRole('gate-agent');
        $this->getJson('/api/v1/gate/flights')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/gate/flights/{$this->flight->id}")->assertForbidden();

        $role = Role::create(['name' => 'Gate lead', 'slug' => 'gate-lead', 'scope' => RoleScope::Airline]);
        $role->permissions()->sync(Permission::query()->whereIn('key', ['gate.access', 'gate.view_all'])->pluck('id'));
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'airline_id' => $this->airline->id]));

        $ids = collect($this->getJson('/api/v1/gate/flights')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->flight->id));
        $this->assertFalse($ids->contains($foreign->id));
        $this->getJson("/api/v1/gate/flights/{$this->flight->id}")->assertOk();
        $this->getJson("/api/v1/gate/flights/{$foreign->id}")->assertForbidden();
        $this->getJson("/api/v1/gate/flights/{$this->flight->id}/passengers")->assertOk();

        $segment = $this->book();
        $this->postJson("/api/v1/gate/flights/{$this->flight->id}/board", ['barcode' => 'X 1A '.$segment->id])->assertForbidden();
        $this->postJson("/api/v1/gate/segments/{$segment->id}/offload", ['type' => 'medical'])->assertForbidden();
    }

    public function test_go_show_passenger_is_added_at_the_counter(): void
    {
        $this->actingAsRole('station-agent');
        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/open")->assertOk();

        $this->postJson("/api/v1/dcs/flights/{$this->flight->id}/passengers", $this->passengerPayload(['last_name' => 'Gantulga']))
            ->assertCreated()->assertJsonPath('data.last_name', 'GANTULGA');

        $this->assertTrue(PassengerSegment::query()->where('flight_id', $this->flight->id)->where('is_go_show', true)->exists());
    }

    public function test_station_agent_only_sees_flights_from_own_station(): void
    {
        $foreign = $this->makeFlight(now()->addHours(5), ['flight_number' => 'TA102',
            'origin_airport_id' => $this->pqc->id, 'destination_airport_id' => $this->ubn->id]);
        $this->actingAsRole('station-agent');

        $this->getJson("/api/v1/dcs/flights/{$foreign->id}")->assertForbidden();
        $this->getJson("/api/v1/dcs/flights/{$this->flight->id}")->assertOk();
    }
}
