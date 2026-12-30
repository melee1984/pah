<?php

namespace Tests\Feature\Api;

use App\Jobs\SendConversationMessagePush;
use App\Jobs\SendTaxiCancellationPush;
use App\Jobs\SendTaxiOfferPush;
use App\Model\Rider\Rider;
use App\Services\FirebasePush;
use App\Services\FirebaseRiderPush;
use App\Services\RiderApiService;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
            'services.google.maps_key' => 'test-general-maps-key',
            'taxi.motorcycle.google_maps_key' => 'test-taxi-maps-key',
            'taxi.preview.routes_key' => 'test-private-route-key',
            'taxi.enabled' => true,
            'taxi.offer_seconds' => 20,
            'taxi.search_seconds' => 120,
            'taxi.pilot_rider_ids' => [11, 12],
            'taxi.bounds' => ['south' => 10, 'north' => 11, 'west' => 123, 'east' => 124],
            'taxi.areas' => [],
            'taxi.car' => ['fare_centavos' => 0, 'earnings_centavos' => 0, 'rider_ids' => []],
        ]);
        Queue::fake([SendTaxiOfferPush::class, SendTaxiCancellationPush::class, SendConversationMessagePush::class]);
        Http::preventStrayRequests();
        Http::fake([
            'https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
                'routes' => [[
                    'distanceMeters' => 1502,
                    'duration' => '424.1s',
                    'polyline' => ['encodedPolyline' => '_p~iF~ps|U_ulLnnqC'],
                ]],
            ]),
            'https://maps.googleapis.com/maps/api/distancematrix/json*' => Http::response([
                'status' => 'OK',
                'rows' => [['elements' => [[
                    'status' => 'OK',
                    'distance' => ['value' => 1502],
                    'duration' => ['value' => 425],
                ]]]],
            ]),
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('api_token')->nullable();
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->string('device_token_food')->nullable();
            $table->string('device')->nullable();
            $table->string('device_token')->nullable();
            $table->timestamps();
        });
        Schema::create('rider', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('rider_api_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->nullable();
            $table->unsignedBigInteger('rider_id');
            $table->unsignedBigInteger('legacy_order_id')->nullable();
            $table->unsignedBigInteger('legacy_booking_id')->nullable();
            $table->string('current_state');
        });
        foreach (['order', 'bookings'] as $bookings) {
            Schema::create($bookings, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
            });
        }
        Schema::create('rider_api_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference');
            $table->unsignedBigInteger('rider_id');
            $table->string('type', 20);
            $table->uuid('delivery_reference')->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_09_15_000000_add_rider_message_visibility_to_rider_api_conversations.php'))->up();
        Schema::create('rider_api_messages', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference');
            $table->unsignedBigInteger('conversation_id');
            $table->uuid('client_message_id')->unique();
            $table->string('sender_type', 20);
            $table->text('body');
            $table->string('status', 20)->default('sent');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('rider_api_message_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
        });
        Schema::create('rider_api_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rider_id');
            $table->text('push_token');
            $table->timestamp('revoked_at')->nullable();
        });
        Schema::create('rider_api_locations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rider_id');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamp('recorded_at');
        });
        (require database_path('migrations/2026_12_27_000000_create_taxi_tables.php'))->up();
        (require database_path('migrations/2026_12_29_000000_add_taxi_service_areas_to_rider_table.php'))->up();

        DB::table('users')->insert([
            ['id' => 1, 'api_token' => 'test-customer'],
            ['id' => 2, 'api_token' => 'test-other-customer'],
            ['id' => 11, 'api_token' => null],
            ['id' => 12, 'api_token' => null],
        ]);
        (require database_path('migrations/2026_12_29_000001_add_expiry_to_taxi_offers.php'))->up();
        DB::table('rider')->insert([['id' => 11], ['id' => 12]]);
        DB::table('rider_api_locations')->insert([
            ['rider_id' => 11, 'latitude' => 10.32, 'longitude' => 123.91, 'recorded_at' => now()],
            ['rider_id' => 12, 'latitude' => 10.35, 'longitude' => 123.94, 'recorded_at' => now()],
        ]);
        $this->mock(RiderApiService::class, function ($mock) {
            $mock->shouldReceive('riderForUser')->andReturnUsing(
                fn (User $user) => (new Rider)->forceFill(['id' => $user->getKey()]),
            );
            $mock->shouldReceive('rider')->andReturnUsing(
                fn (Request $request) => (new Rider)->forceFill(['id' => $request->user()->getKey()]),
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
        ])->assertCreated()
            ->assertJsonPath('distance_meters', 1502)
            ->assertJsonPath('duration_seconds', 425)
            ->assertJsonPath('fare_centavos', 7002)
            ->json('quote_id');

        Http::assertSent(fn ($request) =>
            $request->url() === 'https://routes.googleapis.com/directions/v2:computeRoutes'
            && $request->hasHeader('X-Goog-Api-Key', 'test-private-route-key')
            && $request->hasHeader('X-Goog-FieldMask', 'routes.distanceMeters,routes.duration')
            && $request['travelMode'] === 'DRIVE'
        );
        Http::assertSentCount(1);

        $this->assertDatabaseHas('taxi_quotes', [
            'id' => $quote,
            'fare_centavos' => 7002,
            'earnings_centavos' => 5602,
        ]);

        $booking = ['quote_id' => $quote];
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', $booking)
            ->assertOk()->assertJsonPath('trip.status', 'searching')->json('trip.id');
        $this->asCustomer()->postJson(self::CUSTOMER.'/trips', $booking)
            ->assertOk()->assertJsonPath('trip.id', $trip);
        $this->asCustomer('test-other-customer')->getJson(self::CUSTOMER."/trips/$trip")->assertNotFound();

        $offer = $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.destination', null)
            ->assertJsonPath('offer.pickup_coordinates', ['latitude' => 10.32, 'longitude' => 123.91])
            ->assertJsonMissingPath('offer.destination_coordinates')
            ->json('offer.id');
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);

        DB::table('rider_api_deliveries')->insert(['rider_id' => 11, 'current_state' => 'picked_up']);
        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertConflict();
        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);

        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertOk()
            ->assertJsonPath('trip.status', 'assigned')
            ->assertJsonPath('trip.booking.pickup_coordinates', ['latitude' => 10.32, 'longitude' => 123.91])
            ->assertJsonPath('trip.booking.destination_coordinates', ['latitude' => 10.33, 'longitude' => 123.90])
            ->assertJsonMissingPath('trip.pickup_pin');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('trip.booking.pickup_coordinates.latitude', 10.32);
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);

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
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('ride_summary.today_earnings_centavos', 5602)
            ->assertJsonPath('ride_summary.activity.0.trip_id', $trip)
            ->assertJsonPath('ride_summary.activity.0.status', 'completed');
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('ride_summary.today_earnings_centavos', 0)
            ->assertJsonCount(0, 'ride_summary.activity');
        $this->travel(1)->day();
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('ride_summary.today_earnings_centavos', 0)
            ->assertJsonPath('ride_summary.activity.0.trip_id', $trip);
        $this->travelBack();

        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")
            ->assertOk()->assertJsonPath('trip.status', 'completed')
            ->assertJsonPath('trip.booking.distance_meters', 1502)
            ->assertJsonPath('trip.booking.duration_seconds', 425)
            ->assertJsonPath('trip.pickup_pin', null);
    }

    public function test_customer_device_registration_saves_the_token_used_by_taxi_pushes(): void
    {
        $this->asCustomer()->postJson('/api/mobile/token/submit', [
            'token' => 'customer-fcm-token',
            'device' => 'customer-device-id',
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => 1,
            'device_token_food' => 'customer-fcm-token',
            'device' => 'customer-fcm-token',
            'device_token' => 'customer-device-id',
        ]);
    }

    public function test_taxi_offer_and_cancellation_pushes_target_the_correct_devices_once(): void
    {
        $this->freezeSecond();
        DB::table('users')->where('id', 1)->update(['device' => 'customer-token']);
        DB::table('users')->where('id', 2)->update(['device_token_food' => 'other-customer-token']);
        DB::table('rider_api_devices')->insert([
            ['rider_id' => 11, 'push_token' => Crypt::encryptString('assigned-rider-token'), 'revoked_at' => null],
            ['rider_id' => 11, 'push_token' => Crypt::encryptString('revoked-token'), 'revoked_at' => now()],
            ['rider_id' => 12, 'push_token' => Crypt::encryptString('other-rider-token'), 'revoked_at' => null],
        ]);

        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');

        $offer = $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->json('offer.id');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.id', $offer);
        $this->assertCount(1, Queue::pushed(SendTaxiOfferPush::class, fn ($job) => $job->offerId === $offer && $job->afterCommit));

        $riderPush = $this->mock(FirebaseRiderPush::class);
        $riderPush->shouldReceive('send')->once()->with(
            'assigned-rider-token',
            'New taxi ride offer',
            \Mockery::type('string'),
            ['type' => 'taxi_offer', 'offer_id' => $offer, 'trip_id' => $trip, 'expires_at' => now()->addSeconds(20)->toIso8601String()],
            \Mockery::on(fn ($expiry) => $expiry->equalTo(now()->addSeconds(20))),
        );
        (new SendTaxiOfferPush($offer))->handle($riderPush);

        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertOk();
        $this->asRider(11)->postJson(self::DRIVER."/trips/$trip/actions/cancel")->assertOk();
        $this->asRider(11)->postJson(self::DRIVER."/trips/$trip/actions/cancel")->assertOk();
        $this->asCustomer()->postJson(self::CUSTOMER."/trips/$trip/cancel")->assertOk();
        $this->assertCount(1, Queue::pushed(SendTaxiCancellationPush::class, fn ($job) => $job->tripId === $trip && $job->afterCommit));

        $customerPush = $this->mock(FirebasePush::class);
        $customerPush->shouldReceive('send')->once()->with(
            'customer-token',
            'Taxi ride cancelled',
            'Your taxi ride has been cancelled.',
            ['type' => 'taxi_trip_cancelled', 'trip_id' => $trip],
        )->andReturn('accepted');
        (new SendTaxiCancellationPush($trip))->handle($customerPush);

        // A queued offer job that runs after cancellation must skip the device.
        (new SendTaxiOfferPush($offer))->handle($riderPush);
    }

    public function test_a_booking_waits_for_an_eligible_rider_and_expires_if_unclaimed(): void
    {
        $route = [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ];
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', $route)->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->assertJsonPath('trip.status', 'searching')->json('trip.id');
        $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')->assertOk()->assertJsonPath('trip.id', $trip);
        $this->assertDatabaseCount('taxi_offers', 0);

        DB::table('rider_api_deliveries')->insert(['rider_id' => 11, 'current_state' => 'picked_up']);
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('offer', null);
        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);
        $offer = $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.trip_id', $trip)->json('offer.id');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.id', $offer);
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('offer', null);
        $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/decline")->assertOk()->assertJsonPath('offer', null);
        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")->assertOk()->assertJsonPath('trip.status', 'searching');

        $nextOffer = $this->asRider(12)->getJson(self::DRIVER.'/state')
            ->assertOk()->assertJsonPath('offer.trip_id', $trip)->json('offer.id');
        $this->asRider(12)->postJson(self::DRIVER."/offers/$nextOffer/accept")
            ->assertOk()->assertJsonPath('trip.status', 'assigned');
        $this->asCustomer()->postJson(self::CUSTOMER."/trips/$trip/cancel")->assertOk();
        $this->assertCount(1, Queue::pushed(SendTaxiCancellationPush::class, fn ($job) => $job->tripId === $trip));

        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', $route)->assertCreated()->json('quote_id');
        $nextTrip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');
        $this->travel(2)->minutes();
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);
        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$nextTrip")->assertOk()->assertJsonPath('trip.status', 'no_driver');
        $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')->assertOk()->assertJsonPath('trip', null);
    }

    public function test_closest_rider_has_an_exclusive_offer_until_it_times_out(): void
    {
        $this->freezeSecond();
        // The rider with the higher ID is closest based on the most recent GPS fix.
        DB::table('rider_api_locations')->insert([
            'rider_id' => 12, 'latitude' => 10.325, 'longitude' => 123.915, 'recorded_at' => now(),
        ]);
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.325, 'longitude' => 123.915],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');

        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);
        $this->assertDatabaseCount('taxi_offers', 1);
        $this->assertDatabaseHas('taxi_offers', ['trip_id' => $trip, 'rider_id' => 12, 'status' => 'pending']);
        $first = $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.trip_id', $trip)
            ->assertJsonPath('offer.expires_at', now()->addSeconds(20)->toIso8601String())
            ->json('offer.id');

        $this->travel(19)->seconds();
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.id', $first);
        $this->travel(1)->seconds();

        $this->asRider(12)->postJson(self::DRIVER."/offers/$first/accept")->assertConflict();
        $second = $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.trip_id', $trip)->json('offer.id');
        $this->assertDatabaseHas('taxi_offers', ['id' => $first, 'status' => 'expired']);
        $this->asRider(11)->postJson(self::DRIVER."/offers/$second/accept")
            ->assertOk()->assertJsonPath('trip.status', 'assigned');
    }

    public function test_booking_offers_the_ride_to_riders_whose_app_is_in_the_background(): void
    {
        $this->freezeSecond();
        foreach ([11, 12] as $rider) {
            $this->asRider($rider)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        }
        // Neither app checks in again, and the last positions are ten minutes old.
        $this->travel(10)->minutes();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->assertJsonPath('trip.status', 'searching')->json('trip.id');

        $first = DB::table('taxi_offers')->where('trip_id', $trip)->sole();
        $this->assertSame(11, (int) $first->rider_id);
        Queue::assertPushed(SendTaxiOfferPush::class, fn ($job) => $job->offerId === $first->id);
        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")->assertOk();
        $this->assertDatabaseCount('taxi_offers', 1);

        // The customer's refresh passes an unanswered offer to the next rider.
        $this->travel(20)->seconds();
        $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')->assertOk();
        $this->assertDatabaseHas('taxi_offers', ['id' => $first->id, 'status' => 'expired']);
        $second = DB::table('taxi_offers')->where('trip_id', $trip)->where('rider_id', 12)->sole();
        Queue::assertPushed(SendTaxiOfferPush::class, 2);

        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.id', $second->id);
        $this->asRider(12)->postJson(self::DRIVER."/offers/$second->id/accept")
            ->assertOk()->assertJsonPath('trip.status', 'assigned');
    }

    public function test_booking_skips_riders_who_are_offline_busy_or_have_an_old_location(): void
    {
        foreach ([11, 12] as $rider) {
            $this->asRider($rider)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        }
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => false])->assertOk();
        DB::table('rider_api_deliveries')->insert(['rider_id' => 12, 'current_state' => 'picked_up']);
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])->assertOk()->json('trip.id');
        $this->assertDatabaseCount('taxi_offers', 0);

        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);
        DB::table('rider_api_locations')->update(['recorded_at' => now()->subMinutes(13)]);
        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")->assertOk();
        $this->assertDatabaseCount('taxi_offers', 0);
    }

    public function test_bookings_still_search_when_the_cached_config_predates_the_timing_settings(): void
    {
        $this->freezeSecond();
        config(['taxi' => Arr::except(config('taxi'), ['offer_seconds', 'search_seconds', 'location_max_age_minutes'])]);
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])->assertOk()->json('trip.id');

        $this->asCustomer()->getJson(self::CUSTOMER."/trips/$trip")->assertOk()->assertJsonPath('trip.status', 'searching');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.trip_id', $trip)
            ->assertJsonPath('offer.expires_at', now()->addSeconds(30)->toIso8601String());
    }

    public function test_admin_can_review_waiting_rides_offers_and_available_drivers(): void
    {
        $route = [
            'pickup' => ['label' => 'Test pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Test destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ];
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', $route)->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');
        DB::table('users')->where('id', 1)->update(['firstname' => 'Test', 'lastname' => 'Customer']);
        DB::table('rider')->where('id', 11)->update(['name' => 'Test rider']);
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('offer.trip_id', $trip);

        (require database_path('migrations/2025_06_09_061326_create_permission_tables.php'))->up();
        $this->app[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        $admin = User::findOrFail(2);
        $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $this->app['auth']->forgetGuards();
        $this->withoutVite()->actingAs($admin, 'web')->get('/data/dashboard/ride-requests')
            ->assertOk()
            ->assertSee('Test pickup')
            ->assertSee('Test destination')
            ->assertSee('Test Customer')
            ->assertSee('User ID 1')
            ->assertSee('Est. ride 8 min')
            ->assertSee('Waiting 0m')
            ->assertSee('s left')
            ->assertSee('Test rider')
            ->assertSee('Pending');
        $this->travel(2)->minutes();
        $this->get('/data/dashboard/ride-requests?status=history')->assertOk()
            ->assertSee('Test pickup')->assertSee('Expired');
        $this->get('/data/dashboard/ride-requests')->assertOk()->assertDontSee('Test pickup');
    }

    public function test_admin_can_enroll_multiple_riders_and_revoke_existing_taxi_access(): void
    {
        config(['taxi.areas' => [
            'pilot-city' => [
                'name' => 'Pilot City',
                'bounds' => config('taxi.bounds'),
                'rider_ids' => [11],
            ],
        ]]);
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk();
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertForbidden();

        (require database_path('migrations/2025_06_09_061326_create_permission_tables.php'))->up();
        $this->app[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        $admin = User::findOrFail(2);
        $admin->assignRole(\Spatie\Permission\Models\Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'web');

        foreach ([11, 12] as $riderId) {
            $this->patch(route('dashboard.riders.taxi-enrollment', $riderId), ['taxi_service_areas' => ['pilot-city']])
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');

        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('offer.trip_id', $trip);
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('offer', null);

        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'web')->patch(route('dashboard.riders.taxi-enrollment', 11))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertForbidden();
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer.trip_id', $trip);
    }

    public function test_motorcycle_quotes_require_a_road_distance(): void
    {
        config(['taxi.preview.routes_key' => null]);

        $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertServiceUnavailable();

        $this->assertDatabaseCount('taxi_quotes', 0);
        Http::assertNothingSent();
    }

    public function test_route_preview_returns_a_signed_google_map_without_creating_a_quote(): void
    {
        config(['taxi.preview' => [
            'routes_key' => 'test-private-route-key',
            'static_key' => 'test-static-map-key',
            'static_signing_secret' => base64_encode('test-signing-secret'),
        ]]);
        $url = $this->asCustomer()->postJson(self::CUSTOMER.'/route-preview', [
            'pickup' => ['latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['latitude' => 10.33, 'longitude' => 123.90],
            'interactive' => true,
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('encoded_polyline', '_p~iF~ps|U_ulLnnqC')
            ->json('map_url');
        $this->assertStringStartsWith('https://maps.googleapis.com/maps/api/staticmap?', $url);
        $this->assertStringContainsString('size=540x450', $url);
        $this->assertStringContainsString('markers=color%3Ablue%7Clabel%3AA%7C10.32%2C123.91', $url);
        $this->assertStringContainsString('markers=color%3Ared%7Clabel%3AB%7C10.33%2C123.9', $url);
        $this->assertStringContainsString('path=color%3A0x2467D9FF%7Cweight%3A5%7Cenc%3A', $url);
        $this->assertStringNotContainsString('test-private-route-key', $url);

        [$signedPath, $signature] = explode('&signature=', substr($url, strlen('https://maps.googleapis.com')), 2);
        $expected = strtr(base64_encode(hash_hmac('sha1', $signedPath, 'test-signing-secret', true)), '+/', '-_');
        $this->assertSame($expected, rawurldecode($signature));
        Http::assertSentCount(1);
        $this->assertDatabaseCount('taxi_quotes', 0);
    }

    public function test_car_quotes_infer_the_area_and_only_offer_to_car_riders(): void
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
                'rider_ids' => [11, 12],
            ],
        ], 'taxi.car' => [
            'fare_centavos' => 15000,
            'earnings_centavos' => 12000,
            'rider_ids' => [12],
        ]]);

        $this->asCustomer()->getJson(self::CUSTOMER.'/service-areas')
            ->assertOk()->assertJsonPath('areas.1.name', 'Samal')
            ->assertJsonPath('car_enabled', true)
            ->assertJsonMissingPath('areas.1.rider_ids');
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();

        $route = [
            'vehicle_type' => 'car',
            'pickup' => ['label' => 'Pickup', 'latitude' => 7.0745, 'longitude' => 125.7084],
            'destination' => ['label' => 'Destination', 'latitude' => 7.1, 'longitude' => 125.71],
        ];
        $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', array_replace($route, [
            'destination' => ['label' => 'Davao City', 'latitude' => 7.1, 'longitude' => 125.6],
        ]))->assertUnprocessable();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', $route)
            ->assertCreated()
            ->assertJsonPath('fare_centavos', 15000)
            ->assertJsonPath('distance_meters', 1502)
            ->assertJsonPath('duration_seconds', 425)
            ->json('quote_id');
        Http::assertSentCount(1);
        $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->assertJsonPath('trip.status', 'searching');
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('offer', null);
        $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.pickup', 'Pickup')
            ->assertJsonPath('offer.vehicle_type', 'car');
    }

    public function test_far_rider_can_claim_a_pending_ride_after_the_closest_rider_had_first_chance(): void
    {
        $this->freezeSecond();
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $this->asRider(12)->patchJson(self::DRIVER.'/availability', ['online' => true])
            ->assertOk()->assertJsonPath('pending_requests', []);
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->json('trip.id');
        $claim = self::DRIVER."/trips/$trip/claim";

        $first = $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer.trip_id', $trip)->assertJsonPath('pending_requests', [])->json('offer.id');
        $pending = $this->asRider(12)->getJson(self::DRIVER.'/state')->assertOk()
            ->assertJsonPath('offer', null)
            ->assertJsonPath('pending_requests.0.trip_id', $trip)
            ->assertJsonPath('pending_requests.0.destination', null)
            ->assertJsonPath('pending_requests.0.opens_at', now()->addSeconds(20)->toIso8601String())
            ->json('pending_requests.0');
        $this->assertEqualsWithDelta(4675, $pending['pickup_distance_meters'], 50);
        $this->assertArrayNotHasKey('destination_coordinates', $pending);
        $this->asRider(12)->postJson($claim)->assertConflict();

        $this->asRider(11)->postJson(self::DRIVER."/offers/$first/decline")->assertOk()
            ->assertJsonPath('pending_requests.0.opens_at', null);
        $this->asRider(12)->postJson($claim)->assertOk()
            ->assertJsonPath('trip.status', 'assigned')->assertJsonPath('trip.booking.destination', 'Destination');
        $this->asRider(12)->postJson($claim)->assertOk()->assertJsonPath('trip.id', $trip);
        $this->asRider(11)->postJson($claim)->assertConflict();
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('pending_requests', []);
    }

    public function test_pending_rides_can_only_be_claimed_by_free_online_riders(): void
    {
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Pickup', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'Destination', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])->assertOk()->json('trip.id');
        $claim = self::DRIVER."/trips/$trip/claim";

        $this->asRider(12)->postJson($claim)->assertConflict();
        $this->assertDatabaseCount('taxi_offers', 0);
        DB::table('taxi_driver_availability')->insert(['rider_id' => 12, 'online' => true, 'updated_at' => now()]);
        DB::table('rider_api_deliveries')->insert(['rider_id' => 12, 'current_state' => 'picked_up']);
        $this->asRider(12)->postJson($claim)->assertConflict();
        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);
        $this->travel(2)->minutes();
        $this->asRider(12)->postJson($claim)->assertConflict();
        $this->assertDatabaseHas('taxi_trips', ['id' => $trip, 'rider_id' => null]);
    }

    public function test_passenger_and_rider_message_each_other_during_a_ride(): void
    {
        DB::table('users')->where('id', 1)->update([
            'firstname' => 'Lara', 'lastname' => 'Cruz', 'device_token_food' => 'customer-token',
        ]);
        DB::table('rider')->where('id', 11)->update(['name' => 'Kapa Rider']);
        DB::table('rider_api_devices')->insert(['rider_id' => 11, 'push_token' => Crypt::encryptString('rider-token')]);
        $this->asRider(11)->patchJson(self::DRIVER.'/availability', ['online' => true])->assertOk();
        $quote = $this->asCustomer()->postJson(self::CUSTOMER.'/quotes', [
            'pickup' => ['label' => 'Ayala', 'latitude' => 10.32, 'longitude' => 123.91],
            'destination' => ['label' => 'IT Park', 'latitude' => 10.33, 'longitude' => 123.90],
        ])->assertCreated()->json('quote_id');

        // Nobody to talk to until a rider accepts.
        $trip = $this->asCustomer()->postJson(self::CUSTOMER.'/trips', ['quote_id' => $quote])
            ->assertOk()->assertJsonPath('trip.conversation_id', null)->json('trip.id');
        $offer = $this->asRider(11)->getJson(self::DRIVER.'/state')->json('offer.id');
        $chat = $this->asRider(11)->postJson(self::DRIVER."/offers/$offer/accept")->assertOk()->json('trip.conversation_id');
        $this->assertNotNull($chat);
        $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')->assertOk()
            ->assertJsonPath('trip.conversation_id', $chat)->assertJsonPath('trip.unread_messages', 0);

        $customerChats = '/api/v1/user/conversations';
        $riderChats = '/api/v1/rider/conversations';
        $message = fn (string $body) => ['client_message_id' => (string) Str::uuid(), 'body' => $body];

        // The passenger writes first and the rider sees it.
        $this->asCustomer()->postJson("$customerChats/$chat/messages", $message('I am at the gate.'))->assertCreated();
        $this->asRider(11)->getJson(self::DRIVER.'/state')->assertOk()->assertJsonPath('trip.unread_messages', 1);
        $this->asRider(11)->getJson($riderChats)->assertOk()->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $chat)
            ->assertJsonPath('conversations.0.booking_type', 'ride')
            ->assertJsonPath('conversations.0.trip_id', $trip)
            ->assertJsonPath('conversations.0.delivery_id', null)
            ->assertJsonPath('conversations.0.participant_type', 'customer')
            ->assertJsonPath('conversations.0.title', 'Lara Cruz')
            ->assertJsonPath('conversations.0.subtitle', 'Motor Taxi · IT Park')
            ->assertJsonPath('conversations.0.last_message.body', 'I am at the gate.')
            ->assertJsonPath('conversations.0.unread_count', 1)
            ->assertJsonPath('conversations.0.can_message', true);
        $this->asRider(11)->postJson("$riderChats/$chat/read")->assertOk();
        $this->asRider(11)->getJson($riderChats)->assertJsonPath('conversations.0.unread_count', 0);

        // The rider answers and the passenger sees it.
        $this->asRider(11)->postJson("$riderChats/$chat/messages", $message('Two minutes away.'))->assertCreated();
        $this->asCustomer()->getJson(self::CUSTOMER.'/trips/current')->assertJsonPath('trip.unread_messages', 1);
        $this->asCustomer()->getJson("$customerChats/$chat")->assertOk()
            ->assertJsonPath('conversation.rider_name', 'Kapa Rider')
            ->assertJsonPath('messages.*.body', ['I am at the gate.', 'Two minutes away.'])
            ->assertJsonPath('messages.*.sender_type', ['customer', 'rider']);

        // Each push reaches only the other person.
        $pushes = Queue::pushed(SendConversationMessagePush::class)->values();
        $this->assertCount(2, $pushes);
        DB::table('rider_api_messages')->update(['read_at' => null]);
        $data = ['type' => 'conversation_message', 'conversation_id' => $chat, 'booking_type' => 'ride'];
        $firebase = \Mockery::mock(FirebasePush::class);
        $firebase->shouldReceive('send')->once()
            ->with('rider-token', 'New message from your customer', 'I am at the gate.', $data)->andReturn('sent');
        $firebase->shouldReceive('send')->once()
            ->with('customer-token', 'New message from your rider', 'Two minutes away.', $data)->andReturn('sent');
        $pushes->each(fn (SendConversationMessagePush $job) => $job->handle($firebase));

        // Nobody else can read or join.
        $this->asCustomer('test-other-customer')->getJson("$customerChats/$chat")->assertNotFound();
        $this->asCustomer('test-other-customer')->getJson($customerChats)->assertOk()->assertJsonCount(0, 'conversations');
        $this->asRider(12)->postJson("$riderChats/$chat/messages", $message('Hi'))->assertNotFound();

        // After the ride the chat stays readable but no longer accepts messages.
        $this->asCustomer()->postJson(self::CUSTOMER."/trips/$trip/cancel")->assertOk();
        $this->asCustomer()->postJson("$customerChats/$chat/messages", $message('Hello?'))->assertForbidden();
        $this->asRider(11)->postJson("$riderChats/$chat/messages", $message('Hello?'))->assertForbidden();
        $this->asCustomer()->getJson("$customerChats/$chat")->assertOk()
            ->assertJsonPath('conversation.can_message', false)->assertJsonCount(2, 'messages');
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
