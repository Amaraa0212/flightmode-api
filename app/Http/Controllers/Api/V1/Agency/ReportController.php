<?php

namespace App\Http\Controllers\Api\V1\Agency;

use App\Enums\SegmentStatus;
use App\Exports\ReconciliationExport;
use App\Http\Controllers\Controller;
use App\Models\Flight;
use App\Services\Access\AccessScope;
use App\Services\Documents\PassengerReconciliation;
use App\Services\Documents\PnlGenerator;
use App\Services\Reports\ReportService;
use App\Support\Spreadsheet\SpreadsheetExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agency portal reports on the flights the agency has quota on. Only the agency's own passengers are counted or
 * named: other agencies' passengers on the same flight stay hidden.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly AccessScope $access,
        private readonly ReportService $reports,
        private readonly PnlGenerator $pnl,
        private readonly PassengerReconciliation $reconciliation,
    ) {}

    /** Flights of the agency's quotas in the period (?from&to, default the last 7 and next 30 days) with its passengers */
    public function flights(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request, now()->subDays(7), now()->addDays(30));
        $agencyId = $request->user()->agency_id;

        $flights = $this->access->flights(Flight::query(), $request->user())
            ->whereBetween('scheduled_departure_at', [$from, $to])
            ->with(['origin', 'destination'])
            ->withCount(['segments as passengers' => fn ($q) => $q
                ->whereNotIn('status', [SegmentStatus::Cancelled->value, SegmentStatus::Waitlisted->value])
                ->whereHas('passenger', fn ($p) => $p->whereNull('infant_of_passenger_id'))
                ->whereHas('passenger.booking', fn ($b) => $b->where('agency_id', $agencyId))])
            ->orderByDesc('scheduled_departure_at')
            ->get();

        return response()->json(['data' => $flights->map(fn (Flight $f) => [
            'id' => $f->id,
            'flight_number' => $f->flight_number,
            'route' => $f->route(),
            'departure_at' => $f->departureAt()->toIso8601String(),
            'status' => $f->status->value,
            'passengers' => (int) $f->passengers,
        ])->values()]);
    }

    /** Departed flights with the airline's times and the agency's passengers and bags (?from&to, default this month) */
    public function station(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request, now()->startOfMonth(), now()->endOfMonth());

        return response()->json(['data' => $this->reports->agencyStation($request->user(), $from->toDateString(), $to->toDateString())]);
    }

    /** SITA PNL of the flight with only the agency's passengers */
    public function pnl(Request $request, Flight $flight): Response
    {
        $this->access->ensureFlight($request->user(), $flight);
        $file = $this->pnl->generate($flight, $request->user()->agency_id);

        return response($file['content'], 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    /** PNL report: the agency's passengers flown / no-show / go-show / offloaded. ?format=json|xlsx */
    public function reconciliation(Request $request, Flight $flight): Response
    {
        $this->access->ensureFlight($request->user(), $flight);
        $format = $request->validate(['format' => ['nullable', Rule::in(['json', 'xlsx'])]])['format'] ?? 'json';
        $document = $this->reconciliation->build($flight, $request->user()->agency_id);

        return $format === 'xlsx'
            ? (new ReconciliationExport($document))->download("{$flight->flight_number}-{$flight->departureAt()->format('Ymd')}-pnl-report.".strtolower(SpreadsheetExport::XLSX))
            : response()->json(['data' => $document]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request, Carbon $from, Carbon $to): array
    {
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        return [
            isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $from->startOfDay(),
            isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : $to->endOfDay(),
        ];
    }
}
