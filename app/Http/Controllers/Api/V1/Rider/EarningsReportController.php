<?php

namespace App\Http\Controllers\Api\V1\Rider;

use App\Services\RiderApiService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Completed deliveries and Motor Taxi rides, with what the rider kept from each. */
class EarningsReportController
{
    private const ITEM_LIMIT = 100;

    public function __invoke(Request $request, RiderApiService $riders): JsonResponse
    {
        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);
        $rider = (int) $riders->rider($request)->id;
        $within = fn (Builder $query, string $column) => $query
            ->when($period['from'] ?? null, fn ($query, $from) => $query->where($column, '>=', Carbon::parse($from)->startOfDay()))
            ->when($period['to'] ?? null, fn ($query, $to) => $query->where($column, '<', Carbon::parse($to)->addDay()->startOfDay()));

        // Commission is what was actually taken from the wallet, so older reports stay
        // correct when the commission rate changes.
        $commissions = DB::table('rider_api_wallet_transactions')
            ->where('rider_id', $rider)->where('type', 'pahatud_commission')->where('related_type', 'delivery')
            ->groupBy('related_reference')
            ->selectRaw('related_reference, -SUM(amount_centavos) as commission');
        $deliveries = $within(DB::table('rider_api_deliveries as delivery')
            ->leftJoinSub($commissions, 'fee', 'fee.related_reference', '=', 'delivery.reference')
            ->where('delivery.rider_id', $rider)->where('delivery.current_state', 'delivered'), 'delivery.completed_at');
        // A completed trip never changes again, so updated_at is when it ended.
        $rides = $within(DB::table('taxi_trips as trip')
            ->join('taxi_quotes as quote', 'quote.id', '=', 'trip.quote_id')
            ->where('trip.rider_id', $rider)->where('trip.status', 'completed'), 'trip.updated_at');

        $deliveryTotals = $this->totals((clone $deliveries)
            ->selectRaw('COUNT(*) as total, SUM(delivery.earnings_centavos) as gross, SUM(COALESCE(fee.commission, 0)) as commission')->first());
        $rideTotals = $this->totals((clone $rides)
            ->selectRaw('COUNT(*) as total, SUM(quote.fare_centavos) as gross, SUM(quote.fare_centavos) - SUM(quote.earnings_centavos) as commission')->first());

        $items = $deliveries->orderByDesc('delivery.completed_at')->limit(self::ITEM_LIMIT)
            ->get(['delivery.reference', 'delivery.merchant_name', 'delivery.dropoff_area', 'delivery.completed_at',
                'delivery.earnings_centavos', 'fee.commission'])
            ->map(fn (object $delivery) => $this->item('delivery', $delivery->reference, $delivery->merchant_name,
                $delivery->dropoff_area, $delivery->completed_at, (int) $delivery->earnings_centavos, (int) $delivery->commission))
            ->concat($rides->orderByDesc('trip.updated_at')->limit(self::ITEM_LIMIT)
                ->get(['trip.id', 'trip.updated_at', 'quote.route', 'quote.fare_centavos', 'quote.earnings_centavos'])
                ->map(function (object $ride) {
                    $route = json_decode($ride->route, true, flags: JSON_THROW_ON_ERROR);

                    return $this->item('ride', $ride->id, $route['pickup']['label'], $route['destination']['label'],
                        $ride->updated_at, (int) $ride->fare_centavos, (int) $ride->fare_centavos - (int) $ride->earnings_centavos);
                }))
            ->sortByDesc('occurred_at')->take(self::ITEM_LIMIT)->values();

        return response()->json([
            'deliveries' => $deliveryTotals,
            'rides' => $rideTotals,
            'total' => [
                'count' => $deliveryTotals['count'] + $rideTotals['count'],
                'earnings_centavos' => $deliveryTotals['earnings_centavos'] + $rideTotals['earnings_centavos'],
            ],
            'items' => $items,
        ]);
    }

    private function totals(object $row): array
    {
        return [
            'count' => (int) $row->total,
            'gross_centavos' => (int) $row->gross,
            'commission_centavos' => (int) $row->commission,
            'earnings_centavos' => (int) $row->gross - (int) $row->commission,
        ];
    }

    private function item(string $type, string $id, ?string $from, ?string $to, ?string $at, int $gross, int $commission): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'from' => $from,
            'to' => $to,
            'occurred_at' => $at ? Carbon::parse($at)->toIso8601String() : null,
            'gross_centavos' => $gross,
            'commission_centavos' => $commission,
            'earnings_centavos' => $gross - $commission,
        ];
    }
}
