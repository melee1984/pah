<?php

$riderIds = static fn ($value) => array_values(array_filter(array_map('intval', explode(',', $value))));
$pilotRiders = $riderIds(env('PAHATUD_TAXI_RIDER_IDS', ''));
$bounds = [
    'south' => env('PAHATUD_TAXI_SOUTH'),
    'north' => env('PAHATUD_TAXI_NORTH'),
    'west' => env('PAHATUD_TAXI_WEST'),
    'east' => env('PAHATUD_TAXI_EAST'),
];
$areas = [
    'digos' => [
        'name' => 'Digos',
        'bounds' => ['south' => 6.725, 'north' => 6.780, 'west' => 125.325, 'east' => 125.380],
        'rider_ids' => $riderIds(env('PAHATUD_TAXI_DIGOS_RIDER_IDS', '')),
    ],
    'davao-city' => [
        'name' => 'Davao City',
        'bounds' => ['south' => 7.000, 'north' => 7.210, 'west' => 125.430, 'east' => 125.670],
        'rider_ids' => $riderIds(env('PAHATUD_TAXI_DAVAO_CITY_RIDER_IDS', env('PAHATUD_TAXI_RIDER_IDS', ''))),
    ],
    'samal' => [
        'name' => 'Samal',
        'bounds' => ['south' => 7.025, 'north' => 7.160, 'west' => 125.675, 'east' => 125.775],
        'rider_ids' => $riderIds(env('PAHATUD_TAXI_SAMAL_RIDER_IDS', '')),
    ],
    'mati' => [
        'name' => 'Mati',
        'bounds' => ['south' => 6.925, 'north' => 6.985, 'west' => 126.190, 'east' => 126.250],
        'rider_ids' => $riderIds(env('PAHATUD_TAXI_MATI_RIDER_IDS', '')),
    ],
];

return [
    'enabled' => (bool) env('PAHATUD_TAXI_ENABLED', false),
    'pilot_rider_ids' => $pilotRiders,
    // How long one rider has to accept, and how long a booking looks for a rider in total.
    'offer_seconds' => max(10, (int) (env('PAHATUD_TAXI_OFFER_SECONDS') ?: 30)),
    'search_seconds' => max(30, (int) (env('PAHATUD_TAXI_SEARCH_SECONDS') ?: 180)),
    // A rider app in the background sends its location about every five minutes, and can miss one.
    'location_max_age_minutes' => max(1, (int) (env('PAHATUD_TAXI_LOCATION_MAX_AGE_MINUTES') ?: 12)),
    'motorcycle' => [
        'google_maps_key' => env('PAHATUD_TAXI_MOTORCYCLE_GOOGLE_MAPS_KEY'),
        'base_fare_centavos' => (int) env('PAHATUD_TAXI_MOTORCYCLE_BASE_FARE_CENTAVOS', 5500),
        'fare_per_km_centavos' => (int) env('PAHATUD_TAXI_MOTORCYCLE_FARE_PER_KM_CENTAVOS', 1000),
        'driver_percent' => (int) env('PAHATUD_TAXI_MOTORCYCLE_DRIVER_PERCENT', 80),
    ],
    'car' => [
        'fare_centavos' => (int) env('PAHATUD_TAXI_CAR_FARE_CENTAVOS', 0),
        'earnings_centavos' => (int) env('PAHATUD_TAXI_CAR_EARNINGS_CENTAVOS', 0),
        'rider_ids' => $riderIds(env('PAHATUD_TAXI_CAR_RIDER_IDS', '')),
    ],
    'bounds' => $bounds,
    'preview' => [
        'routes_key' => env('PAHATUD_TAXI_ROUTES_API_KEY', env('GOOGLE_MAPS_KEY')),
        'static_key' => env('PAHATUD_TAXI_MAPS_STATIC_API_KEY'),
        'static_signing_secret' => env('PAHATUD_TAXI_MAPS_STATIC_SIGNING_SECRET'),
    ],
    'areas' => array_intersect_key($areas, array_flip(array_map('trim', explode(',', env('PAHATUD_TAXI_SERVICE_AREAS', ''))))),
];
