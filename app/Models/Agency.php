<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Agency extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'api_enabled' => 'boolean', 'chinggis_sync' => 'boolean', 'open_jaw' => 'boolean'];
    }

    /** Sales channels an agency can be (own channels of an airline are usually not travel agencies) */
    public const CHANNELS = ['agency', 'ticket_office', 'web', 'call_center'];

    /** Passenger Excel layouts: the FlightMode template, or Oyu Tolgoi's transport report */
    public const IMPORT_STANDARD = 'standard';

    public const IMPORT_OT = 'ot';

    public const IMPORT_FORMATS = [self::IMPORT_STANDARD, self::IMPORT_OT];

    public function importsOtReport(): bool
    {
        return $this->import_format === self::IMPORT_OT;
    }

    /** The airline this agency is a sales channel of; null = a global agency */
    public function ownerAirline(): BelongsTo
    {
        return $this->belongsTo(Airline::class, 'owner_airline_id');
    }

    public function airlines(): BelongsToMany
    {
        return $this->belongsToMany(Airline::class)->withPivot(['is_active', 'can_import_passengers', 'can_assign_seats'])->withTimestamps();
    }

    /** May sell this airline now: the agency is active and its contract with the airline (Agents permission) is too. */
    public static function sellsFor(int $agencyId, int $airlineId): bool
    {
        return self::query()->whereKey($agencyId)->where('is_active', true)
            ->whereHas('airlines', fn ($q) => $q->whereKey($airlineId)->where('agency_airline.is_active', true))
            ->exists();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(AgencyAllocation::class);
    }
}
