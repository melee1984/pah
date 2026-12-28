<?php

return [
    'enabled' => (bool) env('PAHATUD_TAXI_ENABLED', false),
    'pilot_rider_ids' => array_filter(array_map('intval', explode(',', env('PAHATUD_TAXI_RIDER_IDS', '')))),
    'fare_centavos' => 9500,
    'earnings_centavos' => 7600,
    // Configure the pilot service boundary before enabling bookings.
    'bounds' => [
        'south' => env('PAHATUD_TAXI_SOUTH'),
        'north' => env('PAHATUD_TAXI_NORTH'),
        'west' => env('PAHATUD_TAXI_WEST'),
        'east' => env('PAHATUD_TAXI_EAST'),
    ],
];
