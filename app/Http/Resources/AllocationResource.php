<?php

namespace App\Http\Resources;

use App\Models\AgencyAllocation;
use App\Services\Access\AccessScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AgencyAllocation */
class AllocationResource extends JsonResource
{
    /** @var array<string, mixed>|null */
    public ?array $usage = null;

    public function withUsage(array $usage): self
    {
        $this->usage = $usage;

        return $this;
    }

    /** @var array{unseen: int, changes: list<array<string, mixed>>}|null */
    public ?array $scheduleChanges = null;

    public function withScheduleChanges(?array $changes): self
    {
        $this->scheduleChanges = $changes;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'airline_id' => $this->airline_id,
            'airline' => $this->whenLoaded('airline', fn () => $this->airline ? ['id' => $this->airline->id, 'name' => $this->airline->name] : null),
            'agency' => $this->whenLoaded('agency', fn () => ['id' => $this->agency->id, 'name' => $this->agency->name]),
            'agency_id' => $this->agency_id,
            // false: the airline made the agency inactive — shown dimmed, the agency cannot book on it
            'agency_active' => $this->agencyActive(),
            'outbound_flight' => new FlightResource($this->whenLoaded('outboundFlight')),
            'return_flight' => new FlightResource($this->whenLoaded('returnFlight')),
            'mode' => $this->mode,
            'seats' => $this->seats,
            'deadline' => $this->deadline->toDateString(),
            'deadline_hours' => $this->deadline_hours,
            'uses_fare_quotas' => $this->uses_fare_quotas,
            'uses_published_fares' => $this->uses_published_fares,
            // unsold fixed seats given back to the flight when the names deadline passed
            'released_at' => $this->released_at?->toIso8601String(),
            'released_seats' => $this->released_seats,
            'is_waitlist' => $this->is_waitlist,
            'cabins' => $this->whenLoaded('cabins', fn () => $this->cabins->mapWithKeys(fn ($c) => [$c->cabin_class->value => $c->seats])),
            'fares' => $this->whenLoaded('fares', fn () => $this->fares->map(fn ($f) => [
                'id' => $f->id,
                'fare_id' => $f->fare_id,
                'fare_class' => $f->fareClass(),
                'cabin_class' => $f->cabin_class->value,
                'seats' => $f->seats,
                'min_fare_seats' => $f->min_fare_seats,
                'fare_amount' => $f->fare?->base_amount ?? $f->fare_amount,
                'fare_max_amount' => $f->fare_max_amount,
                'tax_amount' => $f->fare?->tax_amount ?? $f->tax_amount,
                'child_discount_percent' => $f->fare?->child_discount_percent ?? $f->child_discount_percent,
                'infant_discount_percent' => $f->fare?->infant_discount_percent ?? $f->infant_discount_percent,
                'is_manual' => $f->isManual(),
            ])),
            'usage' => $this->when($this->usage !== null, fn () => $this->usage),
            // agency portal: what the airline lets the agency do (Agents permission)
            'rights' => $this->when((bool) $request->user()?->agency_id, fn () => app(AccessScope::class)->agencyRights($this->resource)),
            // agency portal: which Excel layout the passenger import reads
            'import_format' => $this->when((bool) $request->user()?->agency_id, fn () => $this->agency?->import_format ?? 'standard'),
            // departure / arrival / number / route changes of its flights since the allocation was given (agency portal)
            'schedule_changes' => $this->when($this->scheduleChanges !== null, fn () => $this->scheduleChanges),
            // last push to the Chinggis agent API (agencies with chinggis_sync)
            'chinggis' => [
                'synced_at' => $this->chinggis_synced_at?->toIso8601String(),
                'error' => $this->chinggis_error,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
