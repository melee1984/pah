<?php

namespace App\Http\Controllers\Admin;

use App\Model\Rider\Rider;
use App\Model\Rider\RiderApiLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class TaxiRideController
{
    public function __invoke(Request $request): Response
    {
        $filters = [
            'waiting' => 'Waiting for a rider',
            'active' => 'Active rides',
            'history' => 'Ride history',
        ];
        $filter = $request->validate(['status' => ['nullable', Rule::in(array_keys($filters))]])['status'] ?? 'waiting';
        $now = now();
        $active = ['assigned', 'arrived', 'in_progress'];
        $carRiders = config('taxi.car.rider_ids', []);
        $areas = config('taxi.areas', []);
        $riders = Rider::query()
            ->join('taxi_driver_availability as availability', 'rider.id', '=', 'availability.rider_id')
            ->join('rider_api_locations as location', fn ($join) => $join
                ->where('location.id', '=', RiderApiLocation::latestIdFor('rider.id')))
            ->whereBetween('location.recorded_at', RiderApiLocation::dispatchWindow($now))
            ->where('rider.active', true)
            ->whereNull('rider.archived_at')
            ->where('availability.online', true)
            ->where('availability.updated_at', '>', $now->copy()->subSeconds(30))
            ->whereNotIn('rider.id', DB::table('taxi_trips')->whereNotNull('active_rider_id')->select('active_rider_id'))
            ->whereNotIn('rider.id', DB::table('rider_api_deliveries')->whereNotNull('rider_id')
                ->whereNotIn('current_state', ['delivered', 'cancelled', 'failed'])->select('rider_id'))
            ->orderBy('rider.name')->orderBy('rider.id')
            ->get(['rider.*'])
            ->filter(fn (Rider $rider) => $rider->taxiServiceAreas() !== [])
            ->map(function ($rider) use ($areas, $carRiders) {
                $rider->vehicle = in_array((int) $rider->id, $carRiders, true) ? 'Car' : 'Motorcycle';
                $rider->areas = array_column(array_intersect_key($areas, array_flip($rider->taxiServiceAreas())), 'name');

                return $rider;
            });

        $rides = DB::table('taxi_trips as trips')
            ->join('taxi_quotes as quotes', 'quotes.id', '=', 'trips.quote_id')
            ->leftJoin('rider', 'rider.id', '=', 'trips.rider_id')
            ->leftJoin('users as customers', 'customers.id', '=', 'trips.customer_id')
            ->when($filter === 'waiting', fn ($query) => $query->where('trips.status', 'searching')->where('trips.search_deadline', '>', $now))
            ->when($filter === 'active', fn ($query) => $query->whereIn('trips.status', $active))
            ->when($filter === 'history', fn ($query) => $query->where(fn ($history) => $history
                ->whereIn('trips.status', ['completed', 'cancelled', 'no_driver'])
                ->orWhere(fn ($expired) => $expired->where('trips.status', 'searching')->where('trips.search_deadline', '<=', $now))))
            ->orderByDesc('trips.created_at')->orderByDesc('trips.id')
            ->paginate(25, [
                'trips.id', 'trips.status', 'trips.created_at', 'trips.search_deadline',
                'trips.customer_id', 'customers.firstname', 'customers.lastname',
                'quotes.route', 'quotes.fare_centavos', 'rider.name as rider_name',
            ])
            ->withQueryString();

        $offers = DB::table('taxi_offers as offers')
            ->leftJoin('rider', 'rider.id', '=', 'offers.rider_id')
            ->whereIn('offers.trip_id', $rides->getCollection()->pluck('id'))
            ->orderBy('offers.expires_at')->orderBy('offers.rider_id')
            ->get(['offers.trip_id', 'offers.status', 'offers.expires_at', 'offers.rider_id', 'rider.name'])
            ->groupBy('trip_id');

        return response()->view('dashboard.pages.rides.index', compact('filters', 'filter', 'riders', 'rides', 'offers', 'areas', 'now'))
            ->header('Cache-Control', 'private, no-store');
    }
}
