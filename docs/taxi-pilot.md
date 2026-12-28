# Motor Taxi pilot backend

PH serves Motor Taxi from the dedicated /api/v1/taxi route group. Customer
routes use the existing customer API token, and driver routes use the Rider
session and approved-rider middleware.

## Install on the test environment

Run the additive taxi migration against your intended local or staging database:

```bash
php artisan migrate --path=database/migrations/2026_12_27_000000_create_taxi_tables.php
```

Set the taxi options listed in .env.example. Use approved pilot rider IDs
from the rider table. Enter the geographic rectangle for the agreed test zone
before enabling the feature. Rebuild the configuration cache if the environment
uses one. Both apps must target this PH instance.

The customer app needs PAHATUD_ENABLE_MOTOR_TAXI=true and Rider needs
PAHATUD_ENABLE_LIVE_TAXI=true as Flutter build-time defines. The taxi driver
screen must stay open so it can poll for offers. Use a customer test account
to book inside the zone, an approved pilot rider to accept, and the pickup PIN
from the customer app to start the ride. The customer app should show the
completed trip after Rider completes it.

Verify the routes and run the isolated HTTP flow test:

```bash
php artisan route:list --path=api/v1/taxi
php artisan test --filter=TaxiPilotTest
```

Motorcycle quotes use road distance from Google Distance Matrix. Set
`PAHATUD_TAXI_MOTORCYCLE_GOOGLE_MAPS_KEY` to a server-side key with access to that API.
The fare is PHP 55 plus PHP 10 per
kilometer, prorated by meter. Driver earnings are 80% of the fare, rounded to
the nearest centavo. The motorcycle pricing variables are listed in
`.env.example`. If routing is unavailable, the API returns HTTP 503.
It records trip status and events. Live GPS and settlement are outside this
pilot. The shared rider lock covers the two V1 delivery acceptance paths.
Review legacy or manual assignment flows before enrolling a shared production
driver pool.
