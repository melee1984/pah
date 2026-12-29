<?php

namespace App\Model\Rider;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Rider extends Model
{
    protected $table = 'rider';

    public $timestamps = true;

    protected $fillable = [
        'name',
        'mobile',
        'city',
        'user_id',
        'date_join',
        'license_no',
        'active',
        'is_active',
        'approved_at',
        'archived_at',
    ];

    protected $casts = [
        'active' => 'boolean',
        'is_active' => 'boolean',
        'date_join' => 'datetime',
        'approved_at' => 'datetime',
        'archived_at' => 'datetime',
        'taxi_service_areas' => 'array',
    ];

    public static function taxiEnrollmentOptions(): array
    {
        $areas = config('taxi.areas', []);

        return $areas === [] ? ['global' => 'Accept taxi rides'] : array_map(fn (array $area) => $area['name'], $areas);
    }

    public function taxiServiceAreas(): array
    {
        if ($this->taxi_service_areas !== null) {
            return array_values(array_intersect($this->taxi_service_areas, array_keys(self::taxiEnrollmentOptions())));
        }

        $areas = config('taxi.areas', []);
        if ($areas === []) {
            return in_array((int) $this->id, config('taxi.pilot_rider_ids', []), true) ? ['global'] : [];
        }

        return array_keys(array_filter($areas, fn (array $area) => in_array((int) $this->id, $area['rider_ids'], true)));
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(RiderApiWallet::class, 'rider_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(RiderApiLocation::class, 'rider_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(RiderApiDelivery::class, 'rider_id');
    }

    public function location(): HasOne
    {
        return $this->hasOne(RiderApiLocation::class, 'rider_id')
            ->ofMany(['recorded_at' => 'max', 'id' => 'max']);
    }
}
