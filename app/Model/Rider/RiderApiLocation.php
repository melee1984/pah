<?php

namespace App\Model\Rider;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RiderApiLocation extends Model
{
    protected $table = 'rider_api_locations';

    public static function latestIdFor(string $riderIdColumn): Builder
    {
        return DB::table('rider_api_locations as latest')
            ->select('latest.id')
            ->whereColumn('latest.rider_id', $riderIdColumn)
            ->orderByDesc('latest.recorded_at')
            ->orderByDesc('latest.id')
            ->limit(1);
    }

    /** @return array{CarbonInterface, CarbonInterface} */
    public static function dispatchWindow(CarbonInterface $now, ?int $maxAgeMinutes = null): array
    {
        $maxAgeMinutes = max(1, $maxAgeMinutes ?? (int) config('rider.offer_location_max_age_minutes', 5));

        return [$now->copy()->subMinutes($maxAgeMinutes), $now->copy()->addMinute()];
    }

    protected $fillable = [
        'rider_id',
        'delivery_reference',
        'latitude',
        'longitude',
        'accuracy_meters',
        'heading',
        'speed_mps',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'accuracy_meters' => 'decimal:2',
            'heading' => 'decimal:2',
            'speed_mps' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(Rider::class, 'rider_id');
    }
}
