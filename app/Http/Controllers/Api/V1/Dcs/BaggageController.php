<?php

namespace App\Http\Controllers\Api\V1\Dcs;

use App\Enums\BaggageType;
use App\Enums\Gender;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BaggageRuleResource;
use App\Http\Resources\CheckedBaggageResource;
use App\Models\BaggageRule;
use App\Models\BaggageTag;
use App\Models\CheckedBaggage;
use App\Models\Flight;
use App\Models\PassengerSegment;
use App\Services\Access\AccessScope;
use App\Services\Baggage\BaggagePricing;
use App\Services\Baggage\BaggageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class BaggageController extends Controller
{
    public function __construct(
        private readonly AccessScope $access,
        private readonly BaggageService $baggage,
        private readonly BaggagePricing $pricing,
    ) {}

    /** All baggage of the flight (crew included). ?with_removed=1 adds the bags removed at the counter (removed_at set). */
    public function index(Request $request, Flight $flight): AnonymousResourceCollection
    {
        $this->access->ensureFlight($request->user(), $flight);

        return CheckedBaggageResource::collection(
            $flight->checkedBaggage()
                ->when($request->boolean('with_removed'), fn ($q) => $q->withTrashed())
                ->with(['tags', 'rule', 'remover', 'segment.passenger' => fn ($q) => $q->withTrashed(), 'segment.passenger.booking'])
                ->latest('id')->get()
        );
    }

    /**
     * Rules the counter may use for this passenger: the flight's rules for the passenger's cabin plus the
     * free-bag rule, and how many prepaid (XBAG) pieces the passenger has.
     */
    public function rules(Request $request, PassengerSegment $segment): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $segment->flight);

        // "No baggage rule" charter: every bag is free — no rule to choose
        $rules = $segment->flight->hasNoBaggageRule() ? collect() : $segment->flight->baggageRules()->where('is_active', true)->get()
            ->filter(fn (BaggageRule $r) => $r->cabin_class === null || $r->cabin_class === $segment->cabin_class->value || $r->isSsr(BaggageRule::SSR_FREE))
            ->values();

        return response()->json(['data' => [
            'no_baggage_rule' => $segment->flight->hasNoBaggageRule(),
            'rules' => BaggageRuleResource::collection($rules)->resolve(),
            'prepaid_pieces' => (int) $segment->prepaidBaggage()->sum('pieces'),
            // from the flight's EBAG rules: an extra piece (PC rules) and an excess kg
            'excess_price_per_piece' => $this->pricing->excessRates($segment->flight, $segment)[0],
            'excess_price_per_kg' => $this->pricing->excessRates($segment->flight, $segment)[1],
            'accepted' => CheckedBaggageResource::collection($segment->checkedBaggage()->with('tags', 'rule')->get())->resolve(),
            // apart from `accepted`: a removed bag is shown but never counted
            'removed' => CheckedBaggageResource::collection($segment->checkedBaggage()->onlyTrashed()->with('tags', 'rule', 'remover')->get())->resolve(),
        ]]);
    }

    public function store(Request $request, PassengerSegment $segment): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $segment->flight);
        $data = $request->validate([
            'baggage_rule_id' => [$segment->flight->hasNoBaggageRule() ? 'nullable' : 'required', 'integer', Rule::exists('baggage_rules', 'id')->where('airline_id', $segment->flight->airline_id)],
            'excess_baggage_rule_id' => ['nullable', 'integer', Rule::exists('baggage_rules', 'id')->where('airline_id', $segment->flight->airline_id)],
            'pieces' => ['required', 'integer', 'min:1', 'max:20'],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:999'],
            'description' => ['nullable', 'string', 'max:255'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'waive_reason' => ['nullable', 'string', 'max:500'],
            'waive_authorized_by' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->created('Baggage accepted.', new CheckedBaggageResource($this->baggage->accept($segment, $data)));
    }

    /** Price preview for the counter (same calculation as store) — nothing is saved. */
    public function quote(Request $request, PassengerSegment $segment): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $segment->flight);
        $noRule = $segment->flight->hasNoBaggageRule();
        $data = $request->validate([
            'baggage_rule_id' => [$noRule ? 'nullable' : 'required', 'integer', Rule::exists('baggage_rules', 'id')->where('airline_id', $segment->flight->airline_id)],
            'pieces' => ['required', 'integer', 'min:1', 'max:20'],
            'weight_kg' => ['required', 'numeric', 'min:0', 'max:999'],
        ]);

        if ($noRule) {
            return response()->json(['data' => ['free_allowance_kg' => (float) $data['weight_kg'], 'excess_kg' => 0, 'excess_price' => 0,
                'price' => 0, 'excess_pieces' => 0, 'excess_price_per_kg' => 0, 'excess_price_per_piece' => 0, 'remaining_allowance_kg' => null, 'currency' => $segment->flight->airline->currency]]);
        }

        $rule = BaggageRule::query()->findOrFail($data['baggage_rule_id']);
        // same piece check as accepting the bag, so the counter sees the problem before tagging
        $this->baggage->assertPieceLimit($segment, $rule, (int) $data['pieces']);

        return response()->json(['data' => $this->pricing->quote($segment, $rule, (int) $data['pieces'], (float) $data['weight_kg']) + [
            'currency' => $segment->flight->airline->currency,
        ]]);
    }

    public function storeCrew(Request $request, Flight $flight): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $flight);
        $data = $request->validate([
            'crew_name' => ['nullable', 'string', 'max:100'],
            'pieces' => ['nullable', 'integer', 'min:1', 'max:20'],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:999'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->created('Crew baggage accepted.', new CheckedBaggageResource($this->baggage->acceptCrew($flight, $data)));
    }

    public function storeCargo(Request $request, Flight $flight): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $flight);
        $data = $request->validate([
            'pieces' => ['nullable', 'integer', 'min:1', 'max:50'],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:9999'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->created('Cargo accepted.', new CheckedBaggageResource($this->baggage->acceptCargo($flight, $data)));
    }

    public function storeRush(Request $request, Flight $flight): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $flight);
        $data = $request->validate([
            'passenger_name' => ['required', 'string', 'max:100'],
            'original_flight' => ['required', 'string', 'max:50'],
            'phone' => ['required', 'string', 'max:50'],
            'pieces' => ['nullable', 'integer', 'min:1', 'max:20'],
            'weight_kg' => ['required', 'numeric', 'min:0.1', 'max:999'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->created('Rush bag accepted.', new CheckedBaggageResource($this->baggage->acceptRush($flight, $data)));
    }

    public function destroy(Request $request, CheckedBaggage $checkedBaggage): JsonResponse
    {
        $this->access->ensureFlight($request->user(), $checkedBaggage->flight);
        $this->baggage->remove($checkedBaggage);

        return $this->deleted('Baggage removed.');
    }

    /** Data for printing one bag tag (the frontend renders the CODE128 barcode from tag_number). */
    public function tag(Request $request, BaggageTag $tag): JsonResponse
    {
        $tag->load(['flight.airline', 'flight.destination', 'flight.origin', 'checkedBaggage.segment.passenger']);
        $this->access->ensureFlight($request->user(), $tag->flight);
        if (! $tag->checkedBaggage) {
            throw BusinessRuleException::make('baggage_removed', "Bag {$tag->tag_number} was removed; its tag cannot be printed.");
        }

        $flight = $tag->flight;
        $baggage = $tag->checkedBaggage;
        $passenger = $baggage->segment?->passenger;

        return response()->json(['data' => [
            'tag_number' => $tag->tag_number,
            'barcode' => $tag->tag_number,
            'airline' => [
                'name' => $flight->airline->name,
                'iata_code' => $flight->airline->iata_code,
                'logo_url' => $flight->airline->logoUrl(),
                'layout' => $flight->airline->bag_tag_layout,
                'bag_tag_rotation' => (int) $flight->airline->bag_tag_rotation,
            ],
            'flight_number' => $flight->flight_number,
            'date' => $flight->departureAt()->copy()->timezone($flight->origin->timezone)->format('dM'),
            'origin' => $flight->origin->iata_code,
            'destination' => ['code' => $flight->destination->iata_code, 'city' => $flight->destination->city, 'name' => $flight->destination->name],
            'passenger' => $passenger ? $passenger->last_name.'/'.$passenger->first_name
                : match ($baggage->type) {
                    BaggageType::Cargo => 'CARGO',
                    BaggageType::Rush => (string) $baggage->rush_passenger_name,
                    default => $baggage->crew_name ? 'CREW '.$baggage->crew_name : 'CREW',
                },
            'passenger_title' => $passenger ? ($passenger->gender === Gender::Female ? 'MRS' : 'MR') : null,
            'is_crew' => $baggage->type === BaggageType::Crew,
            'is_cargo' => $baggage->type === BaggageType::Cargo,
            'is_rush' => $baggage->type === BaggageType::Rush,
            'original_flight' => $baggage->rush_original_flight,
            'phone' => $baggage->rush_phone,
            'description' => $baggage->type === BaggageType::Cargo ? $baggage->description : null,
            'pnr' => $passenger?->booking?->pnr,
            'piece' => $baggage->tags()->where('sequence', '<=', $tag->sequence)->count().'/'.$baggage->pieces,
            'weight_kg' => $baggage->weight_kg,
        ]]);
    }
}
