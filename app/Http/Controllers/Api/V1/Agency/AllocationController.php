<?php

namespace App\Http\Controllers\Api\V1\Agency;

use App\Enums\FlightServiceType;
use App\Enums\FlightStatus;
use App\Http\Controllers\Api\V1\Admin\AllocationController as AdminAllocationController;
use App\Http\Controllers\Controller;
use App\Http\Resources\AllocationResource;
use App\Http\Resources\PassengerResource;
use App\Models\AgencyAllocation;
use App\Models\AirlineSsr;
use App\Services\Access\AccessScope;
use App\Services\Agency\AgencySeatService;
use App\Services\Allocation\AllocationService;
use App\Services\Allocation\ScheduleChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** The agency's own allocations (legacy agent "schedule list" / "schedule detail"). */
class AllocationController extends Controller
{
    public function __construct(
        private readonly AccessScope $access,
        private readonly AllocationService $allocations,
        private readonly ScheduleChanges $scheduleChanges,
    ) {}

    /**
     * ?status=active|past|cancelled|changed &search= &sort=asc|desc (by departure; upcoming first by default, others latest first)
     *   active    → departs more than 2 hours from now
     *   past      → departed (or about to)
     *   cancelled → the outbound or the return flight was cancelled
     *   changed   → a schedule change since the quota was given (flights from the last 3 months on)
     * ?period=week|month|all — departures within 7 / 31 days of now, on the tab's side (upcoming: ahead, departed:
     *   back, cancelled / changed: both). Without it every quota (the partner API).
     * ?route=UBN-PEK (or route[]=…) — the outbound or the return flight flies that route.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->input('status');
        $cutoff = now()->addHours(2);
        $search = trim((string) $request->input('search'));
        $direction = in_array($request->input('sort'), ['asc', 'desc'], true) ? $request->input('sort') : (in_array($status, ['past', 'cancelled', 'changed'], true) ? 'desc' : 'asc');

        $allocations = $this->access->allocations(AgencyAllocation::query(), $request->user())
            ->with(['airline', 'agency', 'cabins', 'fares.fare', 'outboundFlight.origin', 'outboundFlight.destination', 'returnFlight.origin', 'returnFlight.destination'])
            ->join('flights', 'flights.id', '=', 'agency_allocations.outbound_flight_id')
            // a raw join sees deleted flights too: their allocations have no flight to show
            ->whereNull('flights.deleted_at')
            ->when(true, fn ($q) => match ($status) {
                'past' => $q->where('flights.scheduled_departure_at', '<', $cutoff),
                'cancelled' => $q->where(fn ($x) => $x->where('flights.status', FlightStatus::Cancelled->value)
                    ->orWhereHas('returnFlight', fn ($r) => $r->where('status', FlightStatus::Cancelled->value))),
                'changed' => $q->whereKey($this->changedIds($request)),
                default => $q->where('flights.scheduled_departure_at', '>=', $cutoff),
            })
            ->when($search !== '', fn ($q) => $this->searchFlight($q, $search))
            ->when($this->period($request), fn ($q, int $days) => $q->whereBetween('flights.scheduled_departure_at', match ($status) {
                'past' => [now()->subDays($days), $cutoff],
                'cancelled', 'changed' => [now()->subDays($days), now()->addDays($days)],
                default => [$cutoff, now()->addDays($days)],
            }))
            ->when($this->routeFilter($request), fn ($q, array $routes) => $q->where(fn ($x) => $x
                ->whereHas('outboundFlight', fn ($f) => $this->onRoutes($f, $routes))
                ->orWhereHas('returnFlight', fn ($f) => $this->onRoutes($f, $routes))))
            ->orderBy('flights.scheduled_departure_at', $direction)
            ->select('agency_allocations.*')
            ->paginate($request->integer('per_page', 50));

        $changes = $this->scheduleChanges->forMany($allocations->getCollection());
        $allocations->getCollection()->transform(fn ($a) => (new AllocationResource($a))->withUsage($this->allocations->usage($a))
            ->withScheduleChanges($changes[$a->id] ?? null));

        return AllocationResource::collection($allocations);
    }

    /** Routes of the agency's quotas (outbound and return), for the route filter: ["UBN-OTK", "OTK-UBN"] */
    public function routes(Request $request): JsonResponse
    {
        $routes = $this->access->allocations(AgencyAllocation::query(), $request->user())
            ->with(['outboundFlight.origin', 'outboundFlight.destination', 'returnFlight.origin', 'returnFlight.destination'])
            ->whereHas('outboundFlight', fn ($q) => $q->where('scheduled_departure_at', '>=', now()->subYear()))
            ->get()
            ->flatMap(fn (AgencyAllocation $a) => [$a->outboundFlight, $a->returnFlight])
            ->filter()
            ->map(fn ($f) => $f->origin?->iata_code.'-'.$f->destination?->iata_code)
            ->unique()->sort()->values();

        return response()->json(['data' => $routes]);
    }

    /** Days of the period window, or null for all */
    private function period(Request $request): ?int
    {
        return match ($request->input('period')) {
            'week' => 7,
            'month' => 31,
            default => null,
        };
    }

    /** @return list<array{0: string, 1: string}> origin and destination IATA codes */
    private function routeFilter(Request $request): array
    {
        return collect((array) $request->input('route', []))
            ->map(fn ($r) => explode('-', strtoupper(trim((string) $r))))
            ->filter(fn ($p) => count($p) === 2 && $p[0] !== '' && $p[1] !== '')
            ->values()->all();
    }

    /** @param list<array{0: string, 1: string}> $routes */
    private function onRoutes(Builder $flight, array $routes): void
    {
        $flight->where(function ($any) use ($routes) {
            foreach ($routes as [$from, $to]) {
                $any->orWhere(fn ($r) => $r->whereHas('origin', fn ($a) => $a->where('iata_code', $from))
                    ->whereHas('destination', fn ($a) => $a->where('iata_code', $to)));
            }
        });
    }

    /** Quotas whose flights had a schedule change since they were given. @return list<int> */
    private function changedIds(Request $request): array
    {
        $allocations = $this->access->allocations(AgencyAllocation::query(), $request->user())
            ->whereHas('outboundFlight', fn ($q) => $q->where('scheduled_departure_at', '>=', now()->subMonths(3)))
            ->get();

        return array_keys(array_filter($this->scheduleChanges->forMany($allocations), fn ($c) => $c['changes'] !== []));
    }

    /** Every word is in the number or the route of the outbound or the return flight: "OM225", "PEK", "UBN-PEK" */
    private function searchFlight(Builder $query, string $search): void
    {
        foreach (preg_split('/[\s\-→]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $match = fn (Builder $f) => $f->where(fn ($x) => $x->where('flight_number', 'like', "%{$word}%")
                ->orWhereHas('origin', fn ($a) => $a->where('iata_code', 'like', "%{$word}%"))
                ->orWhereHas('destination', fn ($a) => $a->where('iata_code', 'like', "%{$word}%")));
            $query->where(fn ($q) => $q->whereHas('outboundFlight', $match)->orWhereHas('returnFlight', $match));
        }
    }

    public function show(Request $request, AgencyAllocation $allocation): AllocationResource
    {
        $this->access->ensureAllocation($request->user(), $allocation);
        $allocation->load(['cabins', 'fares.fare', 'outboundFlight.origin', 'outboundFlight.destination', 'returnFlight.origin', 'returnFlight.destination']);

        return (new AllocationResource($allocation))->withUsage($this->allocations->usage($allocation))
            ->withScheduleChanges($this->scheduleChanges->forMany(collect([$allocation]))[$allocation->id] ?? null);
    }

    /** Seat map of a charter flight of the allocation (?flight_id = outbound or return) with the agency's passengers. */
    public function seatMap(Request $request, AgencyAllocation $allocation, AgencySeatService $seats): JsonResponse
    {
        $this->ensureSeatRight($request, $allocation);
        $flight = $seats->flight($allocation, $request->integer('flight_id') ?: null);

        return response()->json(['data' => $seats->seatMap($allocation, $flight)]);
    }

    /** Reserve seats: { flight_id?, seats: [{segment_id, seat_number|null}] } — no check-in. */
    public function saveSeats(Request $request, AgencyAllocation $allocation, AgencySeatService $seats): JsonResponse
    {
        $this->ensureSeatRight($request, $allocation);
        $data = $request->validate([
            'flight_id' => ['nullable', 'integer'],
            'seats' => ['required', 'array', 'min:1'],
            'seats.*.segment_id' => ['required', 'integer', 'distinct'],
            'seats.*.seat_number' => ['nullable', 'string', 'max:5'],
        ]);
        $flight = $seats->flight($allocation, $data['flight_id'] ?? null);
        $changed = $seats->assign($allocation, $flight, $data['seats']);

        return $this->success("{$changed} seat(s) saved.", $seats->seatMap($allocation, $flight));
    }

    /** Seats for every passenger of the agency on the flight without one. */
    public function autoSeats(Request $request, AgencyAllocation $allocation, AgencySeatService $seats): JsonResponse
    {
        $this->ensureSeatRight($request, $allocation);
        $flight = $seats->flight($allocation, $request->integer('flight_id') ?: null);
        $changed = $seats->autoAssign($allocation, $flight);

        return $this->success("{$changed} passenger(s) seated.", $seats->seatMap($allocation, $flight));
    }

    private function ensureSeatRight(Request $request, AgencyAllocation $allocation): void
    {
        $this->access->ensureAllocation($request->user(), $allocation);
        $this->access->ensureAgencyRight($request->user(), $allocation, 'assign_seats');
    }

    /** The agency has seen the schedule changes of this allocation's flights (the badge goes away). */
    public function scheduleChangesSeen(Request $request, AgencyAllocation $allocation): JsonResponse
    {
        $this->access->ensureAllocation($request->user(), $allocation);
        $allocation->update(['schedule_change_seen_at' => now()]);

        return response()->json(['message' => 'Schedule changes acknowledged.']);
    }

    public function passengers(Request $request, AgencyAllocation $allocation): AnonymousResourceCollection
    {
        $this->access->ensureAllocation($request->user(), $allocation);

        return PassengerResource::collection(AdminAllocationController::allocationPassengers($allocation));
    }

    /** SSR codes the airline of this allocation accepts. */
    public function ssrCodes(Request $request, AgencyAllocation $allocation): JsonResponse
    {
        $this->access->ensureAllocation($request->user(), $allocation);

        $ssrs = AirlineSsr::query()->with('ssrCode')->where('airline_id', $allocation->airline_id)->get()
            ->map(fn (AirlineSsr $s) => ['code' => $s->ssrCode->code, 'name' => $s->ssrCode->name, 'category' => $s->ssrCode->category,
                'price' => $s->price, 'currency' => $s->currency])
            ->sortBy('code')->values();

        return response()->json(['data' => $ssrs]);
    }

    /**
     * Allocations of the agency to sell a return on, after this flight arrives: the reverse route on the same airline;
     * an agency allowed open jaw on a charter also gets every charter landing where this one departs, on any airline
     * (that trip is two linked bookings, priced at nothing).
     */
    public function returnOptions(Request $request, AgencyAllocation $allocation): AnonymousResourceCollection
    {
        $this->access->ensureAllocation($request->user(), $allocation);
        $allocation->loadMissing(['agency', 'outboundFlight']);
        $outbound = $allocation->outboundFlight;
        $openJaw = (bool) $allocation->agency?->open_jaw && $outbound->isCharter() && ! $allocation->return_flight_id;

        $options = AgencyAllocation::query()->with(['airline', 'outboundFlight.origin', 'outboundFlight.destination', 'fares.fare', 'cabins'])
            ->where('agency_id', $allocation->agency_id)
            ->whereKeyNot($allocation->id)
            ->whereNull('return_flight_id')
            ->whereHas('outboundFlight', fn ($q) => $q
                ->where('destination_airport_id', $outbound->origin_airport_id)
                ->where('scheduled_departure_at', '>', $outbound->scheduled_arrival_at)
                ->when($openJaw, fn ($c) => $c->where('service_type', FlightServiceType::Charter->value))
                ->when(! $openJaw, fn ($c) => $c->where('origin_airport_id', $outbound->destination_airport_id)))
            ->when(! $openJaw, fn ($q) => $q->where('airline_id', $allocation->airline_id))
            ->get()
            // not on an airline that made the agency inactive
            ->filter(fn (AgencyAllocation $a) => $a->agencyActive())
            ->sortBy(fn (AgencyAllocation $a) => $a->outboundFlight->scheduled_departure_at)->values();

        return AllocationResource::collection($options);
    }
}
