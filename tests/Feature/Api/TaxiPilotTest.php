<?php

namespace Tests\Feature\Api;

use App\Model\Rider\Rider;
use App\Services\RiderApiService;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TaxiPilotTest extends TestCase
{
    private const CUSTOMER = '/api/v1/taxi/customer';

    private const DRIVER = '/api/v1/taxi/driver';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'taxi.enabled' => true,
            'taxi.pilot_rider_ids' => [11, 12],
            'taxi.bounds' => ['south' => 10, 'north' => 11, 'west' => 123, 'east' => 124],
            'taxi.areas' => [],
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('api_token')->nullable();
        });
        Schema::create('rider', fn (Blueprint $table) => $table->id());
        Schema::create('rider_api_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rider_id');
            $table->string('current_state');
        });
        (require database_path('migrations/2026_12_27_000000_create_taxi_tables.php'))->up();

        DB::table('users')->insert([
            ['id' => 1, 'api_token' => 'test-customer'],
            ['id' => 2, 'api_token' => 'test-other-customer'],
            ['id' => 11, 'api_token' => null],
            ['id' => 12, 'api_token' => null],
        ]);
        DB::table('rider')->insert([['id' => 11], ['id' => 12]]);
        $this->mock(RiderApiService::class, function ($mock) {
            $mock->shouldReceive('riderForUser')->andReturnUsing(
                fn (User $user) => (new Rider)->forceFill(['id' => $user->getKey()]),
            );
            $mock->shouldReceive('accountStatus')->andReturn(['allowed' => true]);
        });
        $this->withHeader('X-Admin-Request', 'apiRequestHandle001');
    }

    public function test_customer_and_rider_finish_one_trip_through_the_taxi_routes(): void
    {
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();

        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');

        $booking = ['quote_id' => $quote];
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', $booking)
            ->assertOk()->assertJsonPath('trip.status', 'searching')->json('trip.id');
        $this->asCustomer()->postJson(self::CUSTOMER.'/trips', $booking)
            ->assertOk()->assertJsonPath('trip.id', $trip);
        $this->asCustomer('test-other-customer')->getJson(self::CUSTOMER."/trips/$trip")->assertNotFound();

        $offer = $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.destination', null)->json('offer.id');
        $competing = $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->json('offer.id');

        DB::table('rider_api_deliveries')->insert(['rider_id' => 11, 'current_state' => 'picked_up']);
        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertConflict();
        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);

        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertOk()
            ->assertJsonPath('trip.status', 'assigned')->assertJsonMissingPath('trip.pickup_pin');
        $this->asRider(12)->postJson(self::DRIVER."/offers/$competing/accept")->assertConflict();

        $pin = $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')
            ->assertOk()->assertJsonPath('trip.id', $trip)->json('trip.pickup_pin');

        $actions = self::DRIVER."/trips/$trip/actions";
        $this->asRider(11)->postJson("$actions/complete")->assertConflict();
        $this->asRider(11)->postJson("$actions/arrive")->assertOk();
        $this->asRider(11)->postJson("$actions/start", ['pin' => '0000'])->assertUnprocessable();
        $this->asRider(11)->postJson("$actions/start", ['pin' => $pin])
            ->assertOk()->assertJsonPath('trip.status', 'in_progress');
        $this->asRider(11)->postJson("$actions/complete")->assertOk();
        $this->asRider(11)->postJson("$actions/complete")->assertOk();
        $this->assertSame(1, DB::table('taxi_trip_events')->where('status', 'completed')->count());

        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")
            ->assertOk()->assertJsonPath('trip.status', 'completed')
            ->assertJsonPath('trip.pickup_pin', null);
    }

    public function test_service_areas_limit_quotes_and_driver_offers(): void
    {
        config(['taxi.areas' => [
            'davao-city' => [
                'name' => 'Davao City',
                'bounds' => ['south' => 7.000, 'north' => 7.210, 'west' => 125.430, 'east' => 125.670],
                'rider_ids' => [11],
            ],
            'samal' => [
                'name' => 'Samal',
                'bounds' => ['south' => 7.025, 'north' => 7.160, 'west' => 125.675, 'east' => 125.775],
                'rider_ids' => [12],
            ],
        ]]);

        $this->asCustomer()->getJson(self::CUSTOMER.'/service-areas')
            ->assertOk()->assertJsonPath('areas.1.name', 'Samal')
            ->assertJsonMissingPath('areas.1.rider_ids');
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();

        $route = [
            'service_area' => 'samal',
            'pickup' => ['label' => 'Pickup', 'latitude' => 7.0745, 'longitude' => 125.7084],
            'destination' => ['label' => 'Destination', 'latitude' => 7.1, 'longitude' => 125.71],
        ];
        $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', array_replace($route, [
            'destination' => ['label' => 'Davao City', 'latitude' => 7.1, 'longitude' => 125.6],
        ]))->assertUnprocessable();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', $route)
            ->assertCreated()->json('quote_id');
        $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->assertJsonPath('trip.status', 'searching');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.pickup', 'Pickup');
    }

    private function asCustomer(string $token = 'test-customer'): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function asRider(int $id): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(User::findOrFail($id), 'sanctum');
    }
}
