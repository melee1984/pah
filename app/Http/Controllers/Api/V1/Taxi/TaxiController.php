<?php

namespace App\Http\Controllers\Api\V1\Taxi;

use App\Jobs\SendTaxiCancellationPush;
use App\Jobs\SendTaxiOfferPush;
use App\Model\DeliveryDistance;
use App\Model\Rider\Rider;
use App\Model\Rider\RiderApiLocation;
use App\Services\BookingConversations;
use App\Support\DeliveryZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TaxiController
{
    public function serviceAreas(): JsonResponse
    {
        $this->enabled();
        $areas = [];
        foreach (config('taxi.areas', []) as $id => $area) {
            $areas[] = ['id' => $id, 'name' => $area['name'], 'bounds' => $area['bounds']];
        }

        return response()->json([
            'areas' => $areas,
            'car_enabled' => $this->carEnabled(),
        ]);
    }

    public function routePreview(Request $request): JsonResponse
    {
        $this->enabled();
        $route = $request->validate([
            'pickup.latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup.longitude' => ['required', 'numeric', 'between:-180,180'],
            'destination.latitude' => ['required', 'numeric', 'between:-90,90'],
            'destination.longitude' => ['required', 'numeric', 'between:-180,180'],
            'interactive' => ['sometimes', 'boolean'],
        ]);
        $this->serviceAreaForRoute($route);
        $maps = config('taxi.preview');
        $signingKey = base64_decode(strtr($maps['static_signing_secret'] ?? '', '-_', '+/'), true);
        $interactive = $request->boolean('interactive');
        $canSign = $maps['static_key'] && $signingKey;
        $unavailable = fn () => response()->json(['map_url' => null]);
        if (! $interactive && ! $canSign) {
            return $unavailable();
        }

        $routing = $this->computeGoogleRoute(
            $route,
            'routes.polyline.encodedPolyline',
            ['polylineQuality' => 'OVERVIEW'],
        );
        $polyline = $routing['polyline']['encodedPolyline'] ?? null;
        if (! is_string($polyline) || $polyline === '') {
            return $unavailable();
        }

        $preview = [
            'map_url' => $canSign ? $this->signedPreviewUrl($route, $polyline, $maps['static_key'], $signingKey) : null,
        ];
        if ($interactive) {
            $preview['encoded_polyline'] = $polyline;
        }

        return response()->json($preview)->header('Cache-Control', 'private, no-store');
    }

    private function signedPreviewUrl(array $route, string $polyline, string $staticKey, string $signingKey): ?string
    {
        $marker = static fn (array $point, string $color, string $label) => rawurlencode(
            'color:'.$color.'|label:'.$label.'|'.(float) $point['latitude'].','.(float) $point['longitude']
        );
        $path = '/maps/api/staticmap?'.http_build_query([
            'size' => '540x450',
            'scale' => '2',
            'path' => 'color:0x2467D9FF|weight:5|enc:'.$polyline,
            'key' => $staticKey,
        ], '', '&', PHP_QUERY_RFC3986)
            .'&markers='.$marker($route['pickup'], 'blue', 'A')
            .'&markers='.$marker($route['destination'], 'red', 'B');
        $signature = strtr(base64_encode(hash_hmac('sha1', $path, $signingKey, true)), '+/', '-_');
        $url = 'https://maps.googleapis.com'.$path.'&signature='.rawurlencode($signature);
        return strlen($url) <= 16384 ? $url : null;
    }

    public function quote(Request $request): JsonResponse
    {
        $this->enabled();
        $rules = [
            'service_area' => ['sometimes', 'required', 'string', 'max:40'],
            'vehicle_type' => ['sometimes', 'required', 'in:motorcycle,car'],
        ];
        foreach (['pickup', 'destination'] as $point) {
            $rules["$point.label"] = ['required', 'string', 'max:200'];
            $rules["$point.latitude"] = ['required', 'numeric', 'between:-90,90'];
            $rules["$point.longitude"] = ['required', 'numeric', 'between:-180,180'];
        }
        $route = $request->validate($rules);
        $car = ($route['vehicle_type'] ?? 'motorcycle') === 'car';
        abort_if($car && ! $this->carEnabled(), 422, 'Car rides are currently unavailable.');
        $area = $this->serviceAreaForRoute($route);
        if ($area !== null) {
            $route['service_area'] = $area;
        }
        if ($car) {
            $metrics = DeliveryDistance::getRoadRouteMetrics(
                $route['pickup'],
                $route['destination'],
                config('taxi.motorcycle.google_maps_key') ?: config('services.google.maps_key'),
            );
            $fare = config('taxi.car.fare_centavos');
            $earnings = config('taxi.car.earnings_centavos');
        } else {
            $routing = $this->computeGoogleRoute($route, 'routes.distanceMeters,routes.duration');
            $distance = $routing['distanceMeters'] ?? null;
            abort_unless(is_int($distance) && $distance >= 0, 503, 'Route distance is unavailable. Please try again.');
            $metrics = ['distance_meters' => $distance];
            $duration = $routing['duration'] ?? null;
            if (is_string($duration) && preg_match('/^\d+(?:\.\d{1,9})?s$/D', $duration)) {
                $metrics['duration_seconds'] = (int) ceil((float) substr($duration, 0, -1));
            }
            $fare = config('taxi.motorcycle.base_fare_centavos')
                + (int) round($distance * config('taxi.motorcycle.fare_per_km_centavos') / 1000);
            $earnings = (int) round($fare * config('taxi.motorcycle.driver_percent') / 100);
        }
        $route += $metrics ?? [];

        $quote = [
            'id' => (string) Str::uuid(),
            'customer_id' => $request->user()->getAuthIdentifier(),
            'route' => json_encode($route, JSON_THROW_ON_ERROR),
            'fare_centavos' => $fare,
            'earnings_centavos' => $earnings,
            'expires_at' => now()->addMinutes(5),
        ];
        DB::table('taxi_quotes')->insert($quote);

        $payload = ['quote_id' => $quote['id'], 'fare_centavos' => $fare, 'currency' => 'PHP', 'expires_at' => $quote['expires_at']];

        return response()->json($payload + ($metrics ?? []), 201);
    }

    private function computeGoogleRoute(array $route, string $fieldMask, array $options = []): ?array
    {
        $key = config('taxi.preview.routes_key');
        if (! $key) {
            return null;
        }

        $waypoint = static fn (array $point) => ['location' => ['latLng' => [
            'latitude' => (float) $point['latitude'],
            'longitude' => (float) $point['longitude'],
        ]]];
        try {
            $response = Http::connectTimeout(3)->timeout(6)->withHeaders([
                'X-Goog-Api-Key' => $key,
                'X-Goog-FieldMask' => $fieldMask,
            ])->post('https://routes.googleapis.com/directions/v2:computeRoutes', [
                'origin' => $waypoint($route['pickup']),
                'destination' => $waypoint($route['destination']),
                'travelMode' => 'DRIVE',
            ] + $options);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return null;
        }

        $result = $response->json('routes.0');

        return $response->successful() && is_array($result) ? $result : null;
    }

    public function book(Request $request): JsonResponse
    {
        $this->enabled();
        $data = $request->validate(['quote_id' => ['required', 'uuid']]);
        $customer = $request->user()->getAuthIdentifier();
        $this->expireSearches();
        $trip = DB::transaction(function () use ($data, $customer, $request) {
            $request->user()->newQuery()->whereKey($customer)->lockForUpdate()->firstOrFail();
            $quote = DB::table('taxi_quotes')->where('id', $data['quote_id'])->where('customer_id', $customer)->first();
            abort_unless($quote, 404);
            $existing = DB::table('taxi_trips')->where('quote_id', $quote->id)->first();
            if ($existing) {
                return $existing;
            }
            abort_if(now()->greaterThanOrEqualTo($quote->expires_at), 409, 'This quote has expired.');
            abort_if(DB::table('taxi_trips')->where('active_customer_id', $customer)->exists(), 409, 'You already have an active taxi trip.');

            $route = json_decode($quote->route, true, flags: JSON_THROW_ON_ERROR);
            $car = ($route['vehicle_type'] ?? 'motorcycle') === 'car';
            abort_if($car && ! $this->carEnabled(), 422, 'Car rides are currently unavailable.');
            $this->serviceAreaForRoute($route);
            $id = (string) Str::uuid();
            $now = now();
            DB::table('taxi_trips')->insert([
                'id' => $id, 'quote_id' => $quote->id, 'customer_id' => $customer,
                'active_customer_id' => $customer,
                'status' => 'searching',
                'search_deadline' => $now->copy()->addSeconds(config('taxi.search_seconds', 180)),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $trip = $this->trip($id);
            $this->event($id, $trip->status);

            return $trip;
        }, 3);
        $this->dispatchTrip($trip->id);

        return $this->customerResponse($trip);
    }

    public function customerCurrent(Request $request): JsonResponse
    {
        $this->enabled();
        $this->expireSearches();
        $trip = DB::table('taxi_trips')->where('active_customer_id', $request->user()->getAuthIdentifier())->first();
        if ($trip?->status === 'searching') {
            $this->dispatchTrip($trip->id);
        }

        return $trip ? $this->customerResponse($trip) : response()->json(['trip' => null]);
    }

    public function customerTrip(Request $request, string $trip): JsonResponse
    {
        $this->enabled();
        $this->expireSearches();

        $record = $this->ownedTrip($request, $trip);
        if ($record->status === 'searching') {
            $this->dispatchTrip($record->id);
        }

        return $this->customerResponse($record);
    }

    public function customerCancel(Request $request, string $trip): JsonResponse
    {
        $this->enabled();
        $record = DB::transaction(function () use ($request, $trip) {
            $record = $this->ownedTrip($request, $trip, true);
            if ($record->status === 'cancelled') {
                return $record;
            }
            abort_unless(in_array($record->status, ['searching', 'assigned', 'arrived'], true), 409, 'This trip can no longer be cancelled.');
            $this->transition($record, 'cancelled');
            DB::table('taxi_offers')->where('trip_id', $trip)->where('status', 'pending')->update(['status' => 'closed']);

            return $this->trip($trip);
        }, 3);

        return $this->customerResponse($record);
    }

    public function driverState(Request $request): JsonResponse
    {
        $rider = $this->driver($request);
        $this->expireSearches();
        $online = DB::table('taxi_driver_availability')->where('rider_id', $rider)->where('online', true);
        $available = (bool) $online->update(['updated_at' => now()]);
        // An update may report zero affected rows when the heartbeat timestamp is unchanged.
        $available = $available || $online->exists();
        $trip = DB::table('taxi_trips')->where('active_rider_id', $rider)->first();
        $offer = $available && ! $trip ? $this->nextOffer($rider) : null;

        return response()->json([
            'online' => $available,
            'offer' => $offer,
            'pending_requests' => $available && ! $trip ? $this->pendingRequests($rider) : [],
            'trip' => $trip ? $this->payload($trip) : null,
            'ride_summary' => $this->rideSummary($rider),
        ]);
    }

    private function rideSummary(int $rider): array
    {
        $trips = DB::table('taxi_trips as trip')
            ->join('taxi_quotes as quote', 'quote.id', '=', 'trip.quote_id')
            ->where('trip.rider_id', $rider);
        $today = now()->startOfDay();
        $todayEarnings = (clone $trips)->where('trip.status', 'completed')
            ->where('trip.updated_at', '>=', $today)
            ->where('trip.updated_at', '<', $today->copy()->addDay())
            ->sum('quote.earnings_centavos');

        $activity = $trips->whereIn('trip.status', ['completed', 'cancelled'])
            ->orderByDesc('trip.updated_at')->orderByDesc('trip.id')->limit(10)
            ->get(['trip.id', 'trip.status', 'trip.updated_at', 'quote.route', 'quote.earnings_centavos'])
            ->map(function ($trip) {
                $route = json_decode($trip->route, true, flags: JSON_THROW_ON_ERROR);

                return [
                    'trip_id' => $trip->id,
                    'status' => $trip->status,
                    'pickup' => $route['pickup']['label'],
                    'destination' => $route['destination']['label'],
                    'occurred_at' => Carbon::parse($trip->updated_at)->toIso8601String(),
                    'earnings_centavos' => $trip->status === 'completed' ? (int) $trip->earnings_centavos : 0,
                ];
            });

        return ['today_earnings_centavos' => (int) $todayEarnings, 'activity' => $activity];
    }

    /**
     * Every ride still looking for a rider in this rider's service areas, however far
     * away the pickup is. The ride currently offered to this rider is left out.
     */
    private function pendingRequests(int $rider): array
    {
        $driver = $this->enrolledRider($rider);
        $location = RiderApiLocation::query()->where('rider_id', $rider)
            ->orderByDesc('recorded_at')->orderByDesc('id')->first();
        $trips = DB::table('taxi_trips')
            ->join('taxi_quotes', 'taxi_quotes.id', '=', 'taxi_trips.quote_id')
            ->where('taxi_trips.status', 'searching')->where('taxi_trips.search_deadline', '>', now())
            ->whereNotExists(DB::table('taxi_offers')->selectRaw('1')->whereColumn('trip_id', 'taxi_trips.id')
                ->where('rider_id', $rider)->where('status', 'pending')->where('expires_at', '>', now()))
            ->orderBy('taxi_trips.created_at')->orderBy('taxi_trips.id')->limit(50)
            ->get(['taxi_trips.*', 'taxi_quotes.route']);

        $requests = [];
        foreach ($trips as $trip) {
            $route = json_decode($trip->route, true, flags: JSON_THROW_ON_ERROR);
            if (! $this->riderCanServe($driver, $route)) {
                continue;
            }
            $opensAt = $this->reservedUntil($trip->id, $rider);
            $requests[] = $this->booking($trip, null, true) + [
                'pickup_distance_meters' => $location ? (int) round(1000 * app(DeliveryZone::class)->distanceKilometers(
                    (float) $location->latitude, (float) $location->longitude,
                    (float) $route['pickup']['latitude'], (float) $route['pickup']['longitude'],
                )) : null,
                'opens_at' => $opensAt?->toIso8601String(),
            ];
        }

        return $requests;
    }

    /**
     * The closest rider is offered a ride first. Until that first offer is answered or
     * runs out, nobody else can claim the ride. Afterwards it is first come, first served.
     */
    private function reservedUntil(string $trip, int $rider): ?Carbon
    {
        $offers = DB::table('taxi_offers')->where('trip_id', $trip)->limit(2)->get();
        $first = $offers->first();
        if ($offers->count() !== 1 || (int) $first->rider_id === $rider
            || $first->status !== 'pending' || $first->expires_at === null) {
            return null;
        }
        $expiresAt = Carbon::parse($first->expires_at);

        return $expiresAt->isFuture() ? $expiresAt : null;
    }

    private function nextOffer(int $rider): ?array
    {
        $candidates = DB::table('taxi_trips')
            ->join('taxi_quotes', 'taxi_quotes.id', '=', 'taxi_trips.quote_id')
            ->leftJoin('taxi_offers as own_offer', function ($join) use ($rider) {
                $join->on('own_offer.trip_id', '=', 'taxi_trips.id')->where('own_offer.rider_id', $rider);
            })
            ->where('taxi_trips.status', 'searching')->where('taxi_trips.search_deadline', '>', now())
            ->where(fn ($query) => $query->whereNull('own_offer.id')->orWhere('own_offer.status', 'pending'))
            ->orderByRaw('CASE WHEN own_offer.expires_at > ? THEN 0 ELSE 1 END', [now()])
            ->orderBy('taxi_trips.created_at')->orderBy('taxi_trips.id')
            ->get(['taxi_trips.id', 'taxi_quotes.route']);

        foreach ($candidates as $candidate) {
            $route = json_decode($candidate->route, true, flags: JSON_THROW_ON_ERROR);
            $offer = $this->offerTrip($rider, $candidate->id, $route);
            if ($offer !== null) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * Offers a searching ride to the closest free rider without waiting for that rider's
     * app to check in, so the push can reach an app that is in the background.
     */
    private function dispatchTrip(string $tripId): void
    {
        // The ride is already saved. If this fails, the next refresh tries again.
        rescue(function () use ($tripId) {
            $trip = DB::table('taxi_trips')
                ->join('taxi_quotes', 'taxi_quotes.id', '=', 'taxi_trips.quote_id')
                ->where('taxi_trips.id', $tripId)
                ->where('taxi_trips.status', 'searching')->where('taxi_trips.search_deadline', '>', now())
                ->first(['taxi_quotes.route']);
            $offers = DB::table('taxi_offers')->where('trip_id', $tripId);
            if (! $trip || (clone $offers)->where('status', 'pending')->where('expires_at', '>', now())->exists()) {
                return;
            }

            $route = json_decode($trip->route, true, flags: JSON_THROW_ON_ERROR);
            $riders = $this->availableRidersForOffer($tripId, now())->except($offers->pluck('rider_id')->all());
            $closest = $this->closestRider($riders, $route);
            if ($closest) {
                $this->offerTrip((int) $closest->id, $tripId, $route);
            }
        });
    }

    private function closestRider(Collection $riders, array $route): ?Rider
    {
        $distance = app(DeliveryZone::class);
        $pickup = $route['pickup'];

        return $riders->filter(fn (Rider $candidate) => $this->riderCanServe($candidate, $route))
            ->sortBy(fn (Rider $candidate) => $distance->distanceKilometers(
                $pickup['latitude'], $pickup['longitude'],
                $candidate->dispatch_latitude, $candidate->dispatch_longitude,
            ))
            ->first();
    }

    /** Returns this rider's live offer for the ride, creating it when they are next in line. */
    private function offerTrip(int $rider, string $tripId, array $route): ?array
    {
        return DB::transaction(function () use ($rider, $tripId, $route) {
            $driver = Rider::query()->lockForUpdate()->find($rider);
            if (! $driver || ! $this->riderCanServe($driver, $route)) {
                return null;
            }

            // Serialize offer creation and acceptance for this trip across driver polls.
            $trip = $this->trip($tripId, true);
            $now = now();
            if ($trip->status !== 'searching' || $now->greaterThanOrEqualTo($trip->search_deadline)) {
                return null;
            }

            $offers = DB::table('taxi_offers')->where('trip_id', $trip->id);
            (clone $offers)->where('status', 'pending')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '<=', $now))
                ->update(['status' => 'expired']);

            $existing = (clone $offers)->where('status', 'pending')->lockForUpdate()->first();
            $availableRiders = $this->availableRidersForOffer($trip->id, $now);
            if ($existing) {
                $holder = $availableRiders->get($existing->rider_id);
                if ($holder && $this->riderCanServe($holder, $route)) {
                    return (int) $existing->rider_id === $rider
                        ? $this->booking($trip, $existing->id, true, $existing->expires_at)
                        : null;
                }

                (clone $offers)->where('id', $existing->id)->update(['status' => 'closed']);
            }

            if (! $availableRiders->has($rider)) {
                return null;
            }

            $offeredRiders = $offers->pluck('rider_id')->all();
            $closest = $this->closestRider($availableRiders->except($offeredRiders), $route);

            if ((int) $closest?->id !== $rider) {
                return null;
            }

            $id = (string) Str::uuid();
            $expiresAt = $now->copy()->addSeconds(config('taxi.offer_seconds', 30))->min(Carbon::parse($trip->search_deadline))->toDateTimeString();
            DB::table('taxi_offers')->insert([
                'id' => $id, 'trip_id' => $trip->id, 'rider_id' => $rider,
                'status' => 'pending', 'expires_at' => $expiresAt,
            ]);
            SendTaxiOfferPush::dispatch($id)->afterCommit();

            return $this->booking($trip, $id, true, $expiresAt);
        }, 3);
    }

    private function availableRidersForOffer(string $trip, Carbon $now): Collection
    {
        return Rider::query()
            ->join('taxi_driver_availability as availability', 'availability.rider_id', '=', 'rider.id')
            ->join('rider_api_locations as location', fn ($join) => $join
                ->where('location.id', '=', RiderApiLocation::latestIdFor('rider.id')))
            ->where('rider.active', true)
            ->whereNull('rider.archived_at')
            ->where('availability.online', true)
            ->whereBetween('location.recorded_at', RiderApiLocation::dispatchWindow($now, config('taxi.location_max_age_minutes', 12)))
            ->whereNotExists(DB::table('taxi_trips')->selectRaw('1')->whereColumn('active_rider_id', 'rider.id'))
            ->whereNotExists(DB::table('rider_api_deliveries')->selectRaw('1')->whereColumn('rider_id', 'rider.id')
                ->whereNotIn('current_state', ['delivered', 'cancelled', 'failed']))
            ->whereNotExists(DB::table('taxi_offers')->selectRaw('1')->whereColumn('rider_id', 'rider.id')
                ->where('trip_id', '!=', $trip)->where('status', 'pending')->where('expires_at', '>', $now))
            ->orderBy('rider.id')
            ->get(['rider.*', 'location.latitude as dispatch_latitude', 'location.longitude as dispatch_longitude'])
            ->keyBy('id');
    }

    private function riderCanServe(Rider $rider, array $route): bool
    {
        $car = ($route['vehicle_type'] ?? 'motorcycle') === 'car';
        if ($car !== in_array((int) $rider->id, config('taxi.car.rider_ids', []), true) || ($car && ! $this->carEnabled())) {
            return false;
        }

        $areas = config('taxi.areas', []);
        $enrolledAreas = $rider->taxiServiceAreas();
        if ($areas === []) {
            return in_array('global', $enrolledAreas, true);
        }

        $selected = $route['service_area'] ?? null;
        if ($selected !== null) {
            $areas = array_intersect_key($areas, [$selected => true]);
        }

        foreach ($areas as $id => $area) {
            if ($this->stopsWithin($route, $area['bounds'])) {
                return in_array($id, $enrolledAreas, true);
            }
        }

        return false;
    }

    public function availability(Request $request): JsonResponse
    {
        $rider = $this->driver($request);
        $data = $request->validate(['online' => ['required', 'boolean']]);
        DB::transaction(function () use ($rider, $data) {
            $this->enrolledRider($rider, lock: true);
            abort_if(! $data['online'] && DB::table('taxi_trips')->where('active_rider_id', $rider)->exists(), 409, 'Finish the current trip before going offline.');
            DB::table('taxi_driver_availability')->upsert(
                [['rider_id' => $rider, 'online' => $data['online'], 'updated_at' => now()]],
                ['rider_id'],
                ['online', 'updated_at'],
            );
        }, 3);

        return $this->driverState($request);
    }

    public function accept(Request $request, string $offer): JsonResponse
    {
        $rider = $this->driver($request);
        $trip = DB::transaction(function () use ($rider, $offer) {
            $driver = $this->enrolledRider($rider, lock: true);
            $record = $this->ownedOffer($rider, $offer);
            $trip = $this->trip($record->trip_id, true);
            $record = $this->ownedOffer($rider, $offer, true);
            if ($record->status === 'accepted' && (int) $trip->rider_id === $rider) {
                return $trip;
            }
            abort_unless($record->status === 'pending' && $trip->status === 'searching'
                && $record->expires_at !== null && now()->lessThan($record->expires_at)
                && now()->lessThan($trip->search_deadline), 409, 'This offer is no longer available.');

            return $this->assign($trip, $driver, $offer);
        }, 3);

        return response()->json(['trip' => $this->payload($trip)]);
    }

    /** Takes a ride from the pending list, without waiting for it to be offered. */
    public function claim(Request $request, string $trip): JsonResponse
    {
        $rider = $this->driver($request);
        $record = DB::transaction(function () use ($rider, $trip) {
            $driver = $this->enrolledRider($rider, lock: true);
            $record = $this->trip($trip, true);
            if ((int) $record->active_rider_id === $rider) {
                return $record;
            }
            abort_unless($record->status === 'searching' && now()->lessThan($record->search_deadline),
                409, 'This ride is no longer available.');
            abort_if($this->reservedUntil($trip, $rider), 409, 'This ride is being offered to a closer rider. Try again shortly.');
            $offer = DB::table('taxi_offers')->where('trip_id', $trip)->where('rider_id', $rider)->value('id');
            if ($offer === null) {
                $offer = (string) Str::uuid();
                DB::table('taxi_offers')->insert([
                    'id' => $offer, 'trip_id' => $trip, 'rider_id' => $rider,
                    'status' => 'pending', 'expires_at' => $record->search_deadline,
                ]);
            }

            return $this->assign($record, $driver, $offer);
        }, 3);

        return response()->json(['trip' => $this->payload($record)]);
    }

    /** Gives a searching trip to a rider. The rider and trip rows must already be locked. */
    private function assign(object $trip, Rider $driver, string $offer): object
    {
        $rider = (int) $driver->id;
        $route = DB::table('taxi_quotes')->where('id', $trip->quote_id)->value('route');
        abort_unless($this->riderCanServe($driver, json_decode($route, true, flags: JSON_THROW_ON_ERROR)),
            409, 'This offer is no longer available.');
        abort_unless(DB::table('taxi_driver_availability')->where('rider_id', $rider)->where('online', true)->exists(), 409, 'Go online to accept offers.');
        abort_if(DB::table('taxi_trips')->where('active_rider_id', $rider)->exists()
            || DB::table('rider_api_deliveries')->where('rider_id', $rider)
                ->whereNotIn('current_state', ['delivered', 'cancelled', 'failed'])->lockForUpdate()->first(['id']),
            409, 'Finish your active assignment first.');
        DB::table('taxi_offers')->where('trip_id', $trip->id)->where('status', 'pending')->update(['status' => 'closed']);
        DB::table('taxi_offers')->where('id', $offer)->update(['status' => 'accepted']);
        $this->transition($trip, 'assigned', [
            'rider_id' => $rider, 'active_rider_id' => $rider,
            'pickup_pin' => Crypt::encryptString((string) random_int(1000, 9999)),
        ]);
        app(BookingConversations::class)->startRide($trip->id, $rider);

        return $this->trip($trip->id);
    }

    public function decline(Request $request, string $offer): JsonResponse
    {
        $rider = $this->driver($request);
        $trip = DB::transaction(function () use ($rider, $offer) {
            $this->enrolledRider($rider, lock: true);
            $record = $this->ownedOffer($rider, $offer);
            $this->trip($record->trip_id, true);
            $status = $record->expires_at !== null && now()->lessThan($record->expires_at) ? 'declined' : 'expired';
            DB::table('taxi_offers')->where('id', $offer)->where('status', 'pending')->update(['status' => $status]);

            return $record->trip_id;
        }, 3);
        $this->dispatchTrip($trip);

        return $this->driverState($request);
    }

    public function action(Request $request, string $trip, string $action): JsonResponse
    {
        $rider = $this->driver($request);
        $pin = $action === 'start' ? $request->validate(['pin' => ['required', 'digits:4']])['pin'] : null;
        $result = DB::transaction(function () use ($trip, $action, $rider, $pin) {
            $record = $this->trip($trip, true);
            abort_unless((int) $record->rider_id === $rider, 404);
            [$from, $to] = match ($action) {
                'arrive' => [['assigned'], 'arrived'],
                'start' => [['arrived'], 'in_progress'],
                'complete' => [['in_progress'], 'completed'],
                'cancel' => [['assigned', 'arrived'], 'cancelled'],
            };
            if ($record->status === $to) {
                return $record;
            }
            abort_unless(in_array($record->status, $from, true), 409, 'This action is unavailable in the current trip state.');
            if ($action === 'start') {
                abort_if($record->failed_pin_attempts >= 5, 429, 'Pickup verification is locked. Cancel the trip and contact support.');
                if (! hash_equals(Crypt::decryptString($record->pickup_pin), (string) $pin)) {
                    DB::table('taxi_trips')->where('id', $trip)->increment('failed_pin_attempts');

                    return null;
                }
            }
            $this->transition($record, $to, $action === 'start' ? ['pickup_pin' => null] : []);

            return $this->trip($trip);
        }, 3);
        abort_unless($result, 422, 'The pickup PIN is incorrect.');

        return response()->json(['trip' => $this->payload($result)]);
    }

    private function enabled(): void
    {
        abort_unless(config('taxi.enabled'), 404);
    }

    private function carEnabled(): bool
    {
        $fare = config('taxi.car.fare_centavos', 0);
        $earnings = config('taxi.car.earnings_centavos', 0);

        return $earnings > 0 && $fare >= $earnings && config('taxi.car.rider_ids', []) !== [];
    }

    private function serviceAreaForRoute(array $route): ?string
    {
        $areas = config('taxi.areas', []);
        $selected = $route['service_area'] ?? null;
        abort_if($selected !== null && ! isset($areas[$selected]), 422, 'Choose an available taxi service area.');

        if ($areas === []) {
            $bounds = config('taxi.bounds');
            abort_unless(count(array_filter($bounds, 'is_numeric')) === 4
                && $bounds['south'] < $bounds['north'] && $bounds['west'] < $bounds['east'], 503, 'Taxi service zone is unavailable.');
            abort_unless($this->stopsWithin($route, $bounds), 422, 'Both stops must be in the taxi service zone.');

            return null;
        }

        foreach ($selected === null ? $areas : [$selected => $areas[$selected]] as $id => $area) {
            if ($this->stopsWithin($route, $area['bounds'])) {
                return $id;
            }
        }

        abort(422, 'Pickup and destination must both be in the same taxi service area.');
    }

    private function stopsWithin(array $route, array $bounds): bool
    {
        foreach (['pickup', 'destination'] as $stop) {
            $point = $route[$stop];
            if ($point['latitude'] < $bounds['south'] || $point['latitude'] > $bounds['north']
                || $point['longitude'] < $bounds['west'] || $point['longitude'] > $bounds['east']) {
                return false;
            }
        }

        return true;
    }

    private function driver(Request $request): int
    {
        $this->enabled();
        $rider = (int) $request->attributes->get('rider')->id;
        $this->enrolledRider($rider);

        return $rider;
    }

    private function enrolledRider(int $id, bool $lock = false): Rider
    {
        $rider = Rider::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        abort_unless($rider->taxiServiceAreas() !== [], 403, 'Your account is not enrolled in the taxi pilot.');

        return $rider;
    }

    private function trip(string $id, bool $lock = false): object
    {
        $record = DB::table('taxi_trips')->where('id', $id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($record, 404);

        return $record;
    }

    private function ownedTrip(Request $request, string $id, bool $lock = false): object
    {
        $record = $this->trip($id, $lock);
        abort_unless((int) $record->customer_id === (int) $request->user()->getAuthIdentifier(), 404);

        return $record;
    }

    private function ownedOffer(int $rider, string $offer, bool $lock = false): object
    {
        $record = DB::table('taxi_offers')->where('id', $offer)->where('rider_id', $rider)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($record, 404);

        return $record;
    }

    private function expireSearches(): void
    {
        $ids = DB::table('taxi_trips')->where('status', 'searching')->where('search_deadline', '<=', now())->limit(50)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $trip = $this->trip($id, true);
                if ($trip->status === 'searching') {
                    $this->transition($trip, 'no_driver');
                    DB::table('taxi_offers')->where('trip_id', $id)->where('status', 'pending')->update(['status' => 'expired']);
                }
            }, 3);
        }
    }

    private function transition(object $trip, string $status, array $extra = []): void
    {
        if (in_array($status, ['completed', 'cancelled', 'no_driver'], true)) {
            $extra += ['active_rider_id' => null, 'active_customer_id' => null, 'pickup_pin' => null];
        }
        DB::table('taxi_trips')->where('id', $trip->id)->update($extra + ['status' => $status, 'updated_at' => now()]);
        $this->event($trip->id, $status);
        if ($status === 'cancelled') {
            SendTaxiCancellationPush::dispatch($trip->id)->afterCommit();
        }
    }

    private function event(string $trip, string $status): void
    {
        DB::table('taxi_trip_events')->insert(['trip_id' => $trip, 'status' => $status, 'created_at' => now()]);
    }

    private function booking(object $trip, ?string $offer = null, bool $masked = false, ?string $offerExpiresAt = null): array
    {
        $quote = DB::table('taxi_quotes')->where('id', $trip->quote_id)->first();
        $route = json_decode($quote->route, true, flags: JSON_THROW_ON_ERROR);

        return [
            'id' => $offer ?? $trip->id, 'trip_id' => $trip->id,
            'vehicle_type' => $route['vehicle_type'] ?? 'motorcycle',
            'pickup' => $route['pickup']['label'],
            'destination' => $masked ? null : $route['destination']['label'],
            'fare_centavos' => $quote->fare_centavos, 'earnings_centavos' => $quote->earnings_centavos,
            'expires_at' => Carbon::parse($offerExpiresAt ?? $trip->search_deadline)->toIso8601String(),
            'pickup_coordinates' => Arr::only($route['pickup'], ['latitude', 'longitude']),
        ] + ($masked ? [] : [
            'destination_coordinates' => Arr::only($route['destination'], ['latitude', 'longitude']),
        ] + Arr::only($route, ['distance_meters', 'duration_seconds']));
    }

    /** @param 'rider'|'customer' $viewer */
    private function payload(object $trip, string $viewer = 'rider'): array
    {
        return ['id' => $trip->id, 'status' => $trip->status, 'booking' => $this->booking($trip)]
            + app(BookingConversations::class)->rideSummary($trip, $viewer);
    }

    private function customerResponse(object $trip): JsonResponse
    {
        $payload = $this->payload($trip, 'customer');
        unset($payload['booking']['earnings_centavos']);
        $payload['pickup_pin'] = $trip->pickup_pin ? Crypt::decryptString($trip->pickup_pin) : null;

        return response()->json(['trip' => $payload])->header('Cache-Control', 'no-store');
    }
}
