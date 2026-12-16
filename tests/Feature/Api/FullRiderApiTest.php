<?php

namespace Tests\Feature\Api;

use App\Jobs\RedispatchRiderOffers;
use App\Jobs\SendRiderOfferPush;
use App\LibraryStatus;
use App\Model\Orders\Orders;
use App\Model\Rider\Rider as ApiRider;
use App\Model\Riders;
use App\RiderApplication;
use App\Services\FirebaseRiderPush;
use App\Services\RiderDispatchStatus;
use App\Services\RiderOfferDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FullRiderApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_rider_application_accepts_a_seven_character_password(): void
    {
        $this->api()
            ->postJson('/api/v1/rider/auth/register', [
                'full_name' => 'Seven Character',
                'mobile' => '09171234567',
                'city' => 'Cebu City',
                'email' => 'seven-character@example.com',
                'password' => 'letmein',
            ])
            ->assertCreated()
            ->assertJsonPath('application.status', 'draft');
    }

    public function test_login_rejects_a_pending_rider_application(): void
    {
        $this->createUser('pending@example.com');
        RiderApplication::create([
            'reference' => (string) Str::uuid(),
            'email' => 'pending@example.com',
            'password' => 'secret-password',
            'status' => RiderApplication::STATUS_PENDING,
        ]);

        $this->api()
            ->postJson('/api/v1/rider/auth/login', [
                'email' => 'pending@example.com',
                'password' => 'secret-password',
            ])
            ->assertForbidden()
            ->assertJsonPath('account_status', 'pending')
            ->assertJsonPath('capabilities.can_go_online', false);
    }

    public function test_an_approved_rider_can_authenticate_and_use_core_operations(): void
    {
        $token = $this->loginApprovedRider();

        $this->authenticated($token)
            ->getJson('/api/v1/rider/me')
            ->assertOk()
            ->assertJsonPath('account_status', 'approved')
            ->assertJsonPath('capabilities.can_accept_offers', true);

        $this->authenticated($token)
            ->putJson('/api/v1/rider/availability', ['state' => 'available'])
            ->assertOk()
            ->assertJsonPath('availability.state', 'available');

        $this->authenticated($token)
            ->postJson('/api/v1/rider/location', [
                'delivery_id' => null,
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'accuracy_meters' => 12,
                'heading' => 95,
                'speed_mps' => 8.4,
                'recorded_at' => now()->toISOString(),
            ])
            ->assertAccepted();

        $this->authenticated($token)
            ->getJson('/api/v1/rider/dashboard')
            ->assertOk()
            ->assertJsonPath('wallet.available_centavos', 0);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/wallet')
            ->assertOk()
            ->assertJsonPath('wallet.amount_owed_centavos', 0);

        $this->assertDatabaseCount('rider_api_locations', 1);
    }

    public function test_an_authenticated_rider_can_read_availability_and_save_location(): void
    {
        $token = $this->loginApprovedRider();

        $this->authenticated($token)
            ->getJson('/api/v1/rider/availability')
            ->assertOk()
            ->assertJsonPath('availability.state', 'offline');

        $this->authenticated($token)
            ->postJson('/api/v1/rider/location', [
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'recorded_at' => now()->toISOString(),
            ])
            ->assertAccepted();

        $rider = Riders::query()->firstOrFail();
        DB::table('rider_api_locations')->insert([
            'rider_id' => $rider->id,
            'latitude' => 9.0000,
            'longitude' => 122.0000,
            'recorded_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('10.3157000', $rider->location->latitude);
        $this->assertSame('123.8854000', $rider->location->longitude);
        $this->assertSame('10.3157000', ApiRider::query()->findOrFail($rider->id)->location->latitude);
    }

    public function test_rider_can_send_a_heartbeat_and_batch_locations(): void
    {
        $token = $this->loginApprovedRider();
        $heartbeatRecordedAt = now()->subSecond()->startOfSecond();

        $this->authenticated($token)
            ->putJson('/api/v1/rider/availability', ['state' => 'available'])
            ->assertOk()
            ->assertJsonPath('availability.state', 'available');

        $this->authenticated($token)
            ->postJson('/api/v1/rider/availability/heartbeat', [
                'latitude' => '10.3157000',
                'longitude' => '123.8854000',
                'accuracy_meters' => 10.817000389099121,
                'heading' => 0.0,
                'speed_mps' => 0.0,
                'recorded_at' => $heartbeatRecordedAt->toISOString(),
            ])
            ->assertOk()
            ->assertJsonPath('next_heartbeat_seconds', 30)
            ->assertJsonPath('location_recorded', true);

        $heartbeatLocation = DB::table('rider_api_locations')->first();
        $this->assertNotNull($heartbeatLocation);
        $this->assertEqualsWithDelta(10.3157, (float) $heartbeatLocation->latitude, 0.0000001);
        $this->assertEqualsWithDelta(123.8854, (float) $heartbeatLocation->longitude, 0.0000001);
        $this->assertSame(10.82, round((float) $heartbeatLocation->accuracy_meters, 2));
        $this->assertSame($heartbeatRecordedAt->format('Y-m-d H:i:s'), $heartbeatLocation->recorded_at);

        $this->authenticated($token)
            ->postJson('/api/v1/rider/availability/heartbeat')
            ->assertOk()
            ->assertJsonPath('location_recorded', false);

        $this->authenticated($token)
            ->postJson('/api/v1/rider/availability/heartbeat', [
                'latitude' => 10.3158,
                'recorded_at' => now()->toISOString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');

        $this->assertDatabaseCount('rider_api_locations', 1);

        $this->authenticated($token)
            ->postJson('/api/v1/rider/location/batch', [
                'locations' => [
                    [
                        'latitude' => 10.3158,
                        'longitude' => 123.8855,
                        'recorded_at' => now()->subSecond()->toISOString(),
                    ],
                    [
                        'latitude' => 10.3159,
                        'longitude' => 123.8856,
                        'recorded_at' => now()->toISOString(),
                    ],
                ],
            ])
            ->assertAccepted()
            ->assertJsonPath('accepted_count', 2);

        $this->assertDatabaseCount('rider_api_locations', 3);
        $this->assertDatabaseHas('rider_api_availability', ['state' => 'available']);
    }

    public function test_wallet_earnings_returns_delivery_fee_less_pahatud_commission(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');

        DB::table('rider_api_deliveries')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'current_state' => 'delivered',
            'merchant_name' => 'Pahatud Test Store',
            'earnings_centavos' => 10000,
            'commission_percentage' => 12,
            'commission_centavos' => 1200,
            'cod_centavos' => 0,
            'order_count' => 1,
            'is_batched' => false,
            'accepted_at' => now()->subHour(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/wallet/earnings')
            ->assertOk()
            ->assertJsonPath('earnings.today_centavos', 8800)
            ->assertJsonPath('earnings.week_centavos', 8800)
            ->assertJsonPath('earnings.month_centavos', 8800);
    }

    public function test_today_overview_returns_earnings_from_completed_deliveries(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');

        DB::table('rider_api_deliveries')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'current_state' => 'delivered',
            'merchant_name' => 'Pahatud Test Store',
            'earnings_centavos' => 10000,
            'commission_percentage' => 12,
            'commission_centavos' => 1200,
            'cod_centavos' => 0,
            'order_count' => 1,
            'is_batched' => false,
            'accepted_at' => now()->subHour(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/overview/today')
            ->assertOk()
            ->assertJsonPath('overview.total_deliveries', 1)
            ->assertJsonPath('overview.completed_deliveries', 1)
            ->assertJsonPath('overview.total_earnings_centavos', 8800)
            ->assertJsonPath('overview.total_earnings', 88)
            ->assertJsonPath('overview.formatted_total_earnings', '₱88.00');
    }

    public function test_offer_acceptance_and_delivery_events_are_authorized_sequential_and_idempotent(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');
        $deliveryReference = (string) Str::uuid();
        $offerReference = (string) Str::uuid();
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => $deliveryReference,
            'current_state' => 'offered',
            'merchant_name' => 'Pahatud Test Store',
            'pickup_area' => 'Lahug',
            'pickup_address' => 'Lahug, Cebu City',
            'dropoff_area' => 'Mabolo',
            'dropoff_address' => 'Mabolo, Cebu City',
            'earnings_centavos' => 8500,
            'cod_centavos' => 12000,
            'order_count' => 1,
            'is_batched' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_wallets')->updateOrInsert(
            ['rider_id' => $riderId],
            ['credit_amount' => 100, 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('rider_api_offers')->insert([
            'reference' => $offerReference,
            'rider_id' => $riderId,
            'delivery_id' => $deliveryId,
            'status' => 'pending',
            'expires_at' => now()->addMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/offers/current')
            ->assertOk()
            ->assertJsonPath('offer.id', $offerReference)
            ->assertJsonMissingPath('offer.dropoff_address');

        $this->authenticated($token)
            ->postJson("/api/v1/rider/offers/{$offerReference}/accept")
            ->assertOk()
            ->assertJsonPath('delivery.id', $deliveryReference)
            ->assertJsonPath('delivery.state', 'accepted');

        $eventId = (string) Str::uuid();
        $event = [
            'event_id' => $eventId,
            'type' => 'going_to_merchant',
            'occurred_at' => now()->toISOString(),
            'latitude' => 10.3157,
            'longitude' => 123.8854,
        ];

        $this->authenticated($token)
            ->postJson("/api/v1/rider/deliveries/{$deliveryReference}/events", $event)
            ->assertCreated()
            ->assertJsonPath('current_state', 'going_to_merchant');

        $this->authenticated($token)
            ->postJson("/api/v1/rider/deliveries/{$deliveryReference}/events", $event)
            ->assertOk()
            ->assertJsonPath('idempotent_replay', true);

        $this->authenticated($token)
            ->postJson("/api/v1/rider/deliveries/{$deliveryReference}/events", [
                'event_id' => (string) Str::uuid(),
                'type' => 'delivered',
                'occurred_at' => now()->toISOString(),
            ])
            ->assertConflict()
            ->assertJsonPath('current_state', 'going_to_merchant');

        $this->assertDatabaseCount('rider_api_delivery_events', 2);
    }

    public function test_delivery_events_accept_a_numeric_delivery_id(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'current_state' => 'picked_up',
            'earnings_centavos' => 0,
            'cod_centavos' => 0,
            'order_count' => 1,
            'is_batched' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->postJson("/api/v1/rider/deliveries/{$deliveryId}/events", [
                'event_id' => (string) Str::uuid(),
                'type' => 'going_to_customer',
                'occurred_at' => now()->toISOString(),
            ])
            ->assertCreated()
            ->assertJsonPath('current_state', 'going_to_customer');
    }

    public function test_an_owned_delivery_proof_can_be_viewed_inline(): void
    {
        Storage::fake('local');

        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');
        $deliveryReference = (string) Str::uuid();
        $proofReference = (string) Str::uuid();
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => $deliveryReference,
            'rider_id' => $riderId,
            'current_state' => 'proof_captured',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $path = "rider-delivery-proofs/{$deliveryReference}/proof.png";
        Storage::disk('local')->put($path, 'proof-image-content');
        DB::table('rider_api_delivery_proofs')->insert([
            'reference' => $proofReference,
            'delivery_id' => $deliveryId,
            'method' => 'photo',
            'path' => $path,
            'processing_status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->getJson("/api/v1/rider/deliveries/{$deliveryReference}/proof/status")
            ->assertOk()
            ->assertJsonPath(
                'proofs.0.file_url',
                url("/api/v1/rider/deliveries/{$deliveryReference}/proof/{$proofReference}/file"),
            );

        $this->authenticated($token)
            ->get("/api/v1/rider/deliveries/{$deliveryReference}/proof/{$proofReference}/file")
            ->assertOk()
            ->assertHeader('content-disposition', 'inline; filename=proof.png')
            ->assertStreamedContent('proof-image-content');
    }

    public function test_wallet_messaging_notifications_and_settings_endpoints_are_operational(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');
        DB::table('rider_api_wallets')->insert([
            'rider_id' => $riderId,
            'available_centavos' => 20000,
            'pending_centavos' => 0,
            'cash_collected_centavos' => 0,
            'amount_owed_centavos' => 0,
            'daily_cod_limit_centavos' => 100000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $account = $this->authenticated($token)
            ->postJson('/api/v1/rider/wallet/payout-accounts', [
                'method' => 'GCash',
                'account_name' => 'Carlo Juan',
                'account_number' => '09171234567',
            ])
            ->assertCreated()
            ->assertJsonPath('payout_account.masked_account_number', '•••••••4567')
            ->json('payout_account.id');

        $this->authenticated($token)
            ->postJson('/api/v1/rider/wallet/withdrawals', [
                'payout_account_id' => $account,
                'amount_centavos' => 10000,
            ])
            ->assertCreated()
            ->assertJsonPath('withdrawal.status', 'pending');

        $this->authenticated($token)
            ->postJson('/api/v1/rider/conversations', [
                'type' => 'support',
                'subject' => 'Wallet question',
                'message' => 'Please verify my withdrawal.',
                'client_message_id' => (string) Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('conversation.type', 'support');

        $this->authenticated($token)
            ->putJson('/api/v1/rider/notification-preferences', [
                'marketing' => true,
            ])
            ->assertOk()
            ->assertJsonPath('preferences.marketing', true);

        $this->authenticated($token)
            ->putJson('/api/v1/rider/settings', [
                'language' => 'ceb',
                'navigation_app' => 'google_maps',
            ])
            ->assertOk()
            ->assertJsonPath('settings.language', 'ceb');

        $this->authenticated($token)
            ->getJson('/api/v1/rider/profile/performance')
            ->assertOk()
            ->assertJsonPath('performance.completed_deliveries', 0);
    }

    public function test_available_riders_receive_merchant_orders_and_only_one_can_accept(): void
    {
        $firstToken = $this->loginApprovedRider('first-rider@example.com');
        $firstRiderId = DB::table('rider')->latest('id')->value('id');
        $this->loginApprovedRider('second-rider@example.com');
        $secondRiderId = DB::table('rider')->latest('id')->value('id');
        $deliveryReference = (string) Str::uuid();
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => $deliveryReference,
            'current_state' => 'offered',
            'merchant_name' => 'Pahatud Test Store',
            'pickup_area' => 'Lahug',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'dropoff_area' => 'Mabolo',
            'earnings_centavos' => 8500,
            'cod_centavos' => 0,
            'order_count' => 1,
            'is_batched' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_wallets')->updateOrInsert(
            ['rider_id' => $firstRiderId],
            ['credit_amount' => 100, 'created_at' => now(), 'updated_at' => now()],
        );

        foreach ([$firstRiderId, $secondRiderId] as $riderId) {
            DB::table('rider_api_availability')->updateOrInsert(
                ['rider_id' => $riderId],
                ['state' => 'available', 'created_at' => now(), 'updated_at' => now()],
            );
        }
        foreach ([$firstRiderId, $secondRiderId] as $riderId) {
            DB::table('rider_api_locations')->insert([
                'rider_id' => $riderId,
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'recorded_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        app(RiderOfferDispatcher::class)->dispatchPendingForRider($firstRiderId);
        app(RiderOfferDispatcher::class)->dispatchPendingForRider($secondRiderId);

        $firstOffer = DB::table('rider_api_offers')
            ->where('rider_id', $firstRiderId)
            ->where('delivery_id', $deliveryId)
            ->value('reference');
        $secondOffer = DB::table('rider_api_offers')
            ->where('rider_id', $secondRiderId)
            ->where('delivery_id', $deliveryId)
            ->value('reference');
        $this->assertNotNull($firstOffer);
        $this->assertNotNull($secondOffer);
        $this->authenticated($firstToken)
            ->getJson('/api/v1/rider/offers/current')
            ->assertOk()
            ->assertJsonPath('offer.id', $firstOffer);

        $this->authenticated($firstToken)
            ->postJson("/api/v1/rider/offers/{$firstOffer}/accept")
            ->assertOk()
            ->assertJsonPath('delivery.id', $deliveryReference);
        $this->assertDatabaseHas('rider_api_deliveries', [
            'id' => $deliveryId,
            'rider_id' => $firstRiderId,
            'current_state' => 'accepted',
        ]);
        $this->assertDatabaseHas('rider_api_offers', [
            'reference' => $secondOffer,
            'status' => 'expired',
        ]);
    }

    public function test_admin_can_target_an_offer_to_one_eligible_rider(): void
    {
        Bus::fake([SendRiderOfferPush::class]);
        $selectedToken = $this->loginApprovedRider('selected-rider@example.com');
        $selectedRiderId = DB::table('rider')->latest('id')->value('id');
        $this->loginApprovedRider('other-rider@example.com');
        $otherRiderId = DB::table('rider')->latest('id')->value('id');
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'legacy_order_id' => 42,
            'current_state' => 'offered',
            'merchant_name' => 'Pahatud Test Store',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$selectedRiderId, $otherRiderId] as $riderId) {
            DB::table('rider_api_availability')->updateOrInsert(
                ['rider_id' => $riderId],
                ['state' => 'available', 'heartbeat_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            );
            DB::table('rider_api_locations')->insert([
                'rider_id' => $riderId,
                'latitude' => 10.3157,
                'longitude' => 123.8854,
                'recorded_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $order = new Orders;
        $order->id = 42;
        $reference = app(RiderOfferDispatcher::class)->dispatchOrderToRider($order, $selectedRiderId);

        $this->assertNotNull($reference);
        $this->assertDatabaseHas('rider_api_offers', [
            'delivery_id' => $deliveryId,
            'rider_id' => $selectedRiderId,
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('rider_api_offers', [
            'delivery_id' => $deliveryId,
            'rider_id' => $otherRiderId,
        ]);
        $offerReference = DB::table('rider_api_offers')
            ->where('delivery_id', $deliveryId)
            ->where('rider_id', $selectedRiderId)
            ->value('reference');
        $this->authenticated($selectedToken)
            ->getJson('/api/v1/rider/offers/current')
            ->assertOk()
            ->assertJsonPath('offer.id', $offerReference);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 1);
    }

    public function test_pending_delivery_is_offered_only_to_ten_nearest_riders_with_fresh_locations(): void
    {
        Bus::fake([SendRiderOfferPush::class]);
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'legacy_order_id' => 42,
            'current_state' => 'offered',
            'merchant_name' => 'Test Restaurant',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $riderIds = [];
        foreach (range(1, 16) as $position) {
            $riderId = DB::table('rider')->insertGetId([
                'name' => "Rider {$position}",
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $riderIds[] = $riderId;
            DB::table('rider_api_availability')->insert([
                'rider_id' => $riderId,
                'state' => $position === 12 ? 'offline' : 'available',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            // Rider 2 has no registered device but remains eligible for an offer.
            if (! in_array($position, [2, 14], true)) {
                DB::table('rider_api_devices')->insert([
                    'reference' => (string) Str::uuid(),
                    'rider_id' => $riderId,
                    'device_key' => "test-device-{$position}",
                    'push_token' => $position === 16 ? null : Crypt::encryptString("test-token-{$position}"),
                    'revoked_at' => $position === 15 ? now() : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('rider_api_locations')->insert([
                'rider_id' => $riderId,
                'latitude' => 10.3157,
                'longitude' => $position >= 14 ? 123.8854 : 123.8854 + $position * 0.001,
                'recorded_at' => $position === 13 ? now()->subMinutes(6) : now()->subSecond(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // A newer, distant fix must disqualify rider 1's older nearby fix.
        DB::table('rider_api_locations')->insert([
            'rider_id' => $riderIds[0],
            'latitude' => 10.3157,
            'longitude' => 125.0,
            'recorded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dispatcher = app(RiderOfferDispatcher::class);
        $order = new Orders;
        $order->id = 42;
        $dispatcher->dispatchOrder($order);

        $offeredIds = DB::table('rider_api_offers')->where('delivery_id', $deliveryId)
            ->orderBy('rider_id')->pluck('rider_id')->all();
        $expectedRiderIds = array_merge(
            array_slice($riderIds, 1, 7),
            array_slice($riderIds, 13, 3),
        );
        $this->assertEquals($expectedRiderIds, $offeredIds);
        $this->assertContains($riderIds[1], $offeredIds);
        $this->assertDatabaseCount('rider_api_notifications', 10);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 10);

        foreach ($riderIds as $riderId) {
            $dispatcher->dispatchPendingForRider($riderId);
        }
        $this->assertDatabaseCount('rider_api_offers', 10);
        $this->assertDatabaseCount('rider_api_notifications', 10);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 10);
    }

    public function test_offer_push_uses_the_registered_device_token_only_while_offer_is_pending(): void
    {
        $this->loginApprovedRider('push-rider@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'current_state' => 'offered',
            'merchant_name' => 'Test Restaurant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $offerReference = (string) Str::uuid();
        DB::table('rider_api_offers')->insert([
            'reference' => $offerReference,
            'rider_id' => $riderId,
            'delivery_id' => $deliveryId,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sender = Mockery::mock(FirebaseRiderPush::class);
        $sender->shouldReceive('send')->once()->withArgs(function ($token, $title, $body, $data) use ($offerReference) {
            return $token === 'test-push-token-push-rider@example.com'
                && $title === 'New delivery offer'
                && str_contains($body, 'Test Restaurant')
                && $data['offer_id'] === $offerReference;
        });

        $job = new SendRiderOfferPush($riderId, $offerReference);
        $job->handle($sender);
        DB::table('rider_api_offers')->where('reference', $offerReference)->update(['status' => 'expired']);
        $job->handle($sender);
    }

    public function test_offer_push_is_skipped_when_the_rider_has_no_registered_device(): void
    {
        $this->loginApprovedRider('no-push-device@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        DB::table('rider_api_devices')->where('rider_id', $riderId)->delete();
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'current_state' => 'offered',
            'merchant_name' => 'Test Restaurant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $offerReference = (string) Str::uuid();
        DB::table('rider_api_offers')->insert([
            'reference' => $offerReference,
            'rider_id' => $riderId,
            'delivery_id' => $deliveryId,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sender = Mockery::mock(FirebaseRiderPush::class);
        $sender->shouldNotReceive('send');

        (new SendRiderOfferPush($riderId, $offerReference))->handle($sender);

        $this->assertDatabaseHas('rider_api_offers', [
            'reference' => $offerReference,
            'status' => 'pending',
        ]);
    }

    public function test_rider_can_receive_multiple_pending_offers_up_to_a_configurable_limit(): void
    {
        config(['rider.offer_max_pending_per_rider' => 2]);
        Bus::fake([SendRiderOfferPush::class]);
        $token = $this->loginApprovedRider('multiple-offers@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        DB::table('rider_api_availability')->updateOrInsert(
            ['rider_id' => $riderId],
            ['state' => 'available', 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('rider_api_locations')->insert([
            'rider_id' => $riderId,
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'recorded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dispatcher = app(RiderOfferDispatcher::class);
        foreach ([101, 102, 103] as $orderId) {
            DB::table('rider_api_deliveries')->insert([
                'reference' => (string) Str::uuid(),
                'legacy_order_id' => $orderId,
                'current_state' => 'offered',
                'merchant_name' => "Restaurant {$orderId}",
                'pickup_latitude' => 10.3157,
                'pickup_longitude' => 123.8854,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $order = new Orders;
            $order->id = $orderId;
            $dispatcher->dispatchOrder($order);
        }

        $offers = $this->authenticated($token)->getJson('/api/v1/rider/offers')
            ->assertOk()->json('offers');
        $this->assertCount(2, $offers);
        $this->assertDatabaseCount('rider_api_offers', 2);
        $this->assertSame(2, DB::table('rider_api_offers')->where('rider_id', $riderId)->count());
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 2);

        DB::table('rider_api_offers')->where('rider_id', $riderId)->orderBy('id')->limit(1)
            ->update(['expires_at' => now()->subSecond()]);
        $thirdOrder = new Orders;
        $thirdOrder->id = 103;
        $dispatcher->dispatchOrder($thirdOrder);

        $this->authenticated($token)->getJson('/api/v1/rider/offers')
            ->assertOk()->assertJsonCount(2, 'offers');
        $this->assertDatabaseCount('rider_api_offers', 3);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 3);
    }

    public function test_scheduled_retry_renews_an_expired_offer_without_resending_a_live_offer(): void
    {
        Bus::fake([SendRiderOfferPush::class]);
        Schema::create('cart', function (Blueprint $table) {
            $table->id();
            $table->string('fulfillment_type')->nullable();
        });
        Schema::create('order', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cart_id');
            $table->timestamp('submitted_at');
            $table->timestamp('store_accepted_at');
            $table->unsignedBigInteger('rider_id')->nullable();
            $table->unsignedBigInteger('accepted_by_rider_id')->nullable();
            $table->unsignedBigInteger('order_status_id');
        });
        $cartId = DB::table('cart')->insertGetId(['fulfillment_type' => 'delivery']);
        DB::table('order')->insert([
            'id' => 801,
            'cart_id' => $cartId,
            'submitted_at' => now()->subMinutes(30),
            'store_accepted_at' => now()->subMinutes(20),
            'order_status_id' => LibraryStatus::STATUS_PROCESSING,
        ]);
        $this->loginApprovedRider('retry-expired-offer@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        DB::table('rider_api_availability')->updateOrInsert(
            ['rider_id' => $riderId],
            ['state' => 'available', 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('rider_api_locations')->insert([
            'rider_id' => $riderId,
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'recorded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'legacy_order_id' => 801,
            'current_state' => 'offered',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $expiredReference = (string) Str::uuid();
        DB::table('rider_api_offers')->insert([
            'reference' => $expiredReference,
            'rider_id' => $riderId,
            'delivery_id' => $deliveryId,
            'status' => 'pending',
            'expires_at' => now()->subMinute(),
            'created_at' => now()->subMinutes(16),
            'updated_at' => now()->subMinute(),
        ]);

        $this->artisan('riders:retry-unassigned-orders')->assertSuccessful();

        $renewed = DB::table('rider_api_offers')->where('delivery_id', $deliveryId)->first();
        $this->assertDatabaseCount('rider_api_offers', 1);
        $this->assertSame('pending', $renewed->status);
        $this->assertNotSame($expiredReference, $renewed->reference);
        $this->assertTrue(now()->lessThan($renewed->expires_at));
        $this->assertNull(DB::table('order')->where('id', 801)->value('rider_id'));

        $this->artisan('riders:retry-unassigned-orders')->assertSuccessful();

        $this->assertDatabaseCount('rider_api_offers', 1);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 1);
    }

    public function test_dispatch_status_distinguishes_expired_offers_and_awaiting_pickup(): void
    {
        $riderId = DB::table('rider')->insertGetId([
            'name' => 'Status Rider',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'legacy_order_id' => 802,
            'current_state' => 'offered',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_offers')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'delivery_id' => $deliveryId,
            'status' => 'expired',
            'expires_at' => now()->subMinute(),
            'created_at' => now()->subMinutes(16),
            'updated_at' => now(),
        ]);
        $order = (object) [
            'id' => 802,
            'rider_id' => null,
            'accepted_by_rider_id' => null,
            'store_accepted_at' => now(),
            'order_status_id' => 3,
        ];

        $status = app(RiderDispatchStatus::class)->forOrders(collect([$order]))->get(802);
        $this->assertSame('offer_expired', $status['status']);
        $this->assertSame('Rider offer expired', $status['label']);

        DB::table('rider_api_deliveries')->where('id', $deliveryId)->update([
            'rider_id' => $riderId,
            'current_state' => 'accepted',
        ]);
        $order->order_status_id = 4;
        $status = app(RiderDispatchStatus::class)->forOrders(collect([$order]))->get(802);
        $this->assertSame('awaiting_pickup', $status['status']);
        $this->assertSame('Awaiting rider pickup', $status['label']);
    }

    public function test_accepting_one_offer_closes_the_riders_other_pending_offers(): void
    {
        Bus::fake([RedispatchRiderOffers::class]);
        $token = $this->loginApprovedRider('accept-multiple@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        $offerReferences = [];
        foreach ([1, 2] as $number) {
            $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
                'reference' => (string) Str::uuid(),
                'current_state' => 'offered',
                'merchant_name' => "Restaurant {$number}",
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $offerReferences[] = (string) Str::uuid();
            DB::table('rider_api_offers')->insert([
                'reference' => $offerReferences[$number - 1],
                'rider_id' => $riderId,
                'delivery_id' => $deliveryId,
                'status' => 'pending',
                'expires_at' => now()->addMinutes(15),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->authenticated($token)->getJson('/api/v1/rider/offers')
            ->assertOk()->assertJsonCount(2, 'offers');
        $this->authenticated($token)
            ->postJson('/api/v1/rider/offers/'.$offerReferences[0].'/accept')
            ->assertOk();
        $this->assertDatabaseHas('rider_api_offers', [
            'reference' => $offerReferences[0],
            'status' => 'accepted',
        ]);
        $this->assertDatabaseHas('rider_api_offers', [
            'reference' => $offerReferences[1],
            'status' => 'expired',
        ]);
        $this->authenticated($token)->getJson('/api/v1/rider/offers')
            ->assertOk()->assertJsonCount(0, 'offers');
        Bus::assertDispatched(RedispatchRiderOffers::class, fn (RedispatchRiderOffers $job) => $job->deliveryIds === [$deliveryId]);
    }

    public function test_redispatch_revalidates_and_renews_a_compatible_add_on_offer(): void
    {
        Bus::fake([SendRiderOfferPush::class]);
        $this->loginApprovedRider('redispatch-add-on@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        DB::table('rider_api_availability')->updateOrInsert(
            ['rider_id' => $riderId],
            ['state' => 'active_delivery', 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('rider_api_locations')->insert([
            'rider_id' => $riderId,
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'recorded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('rider_api_deliveries')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'current_state' => 'accepted',
            'merchant_name' => 'First Merchant',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'dropoff_latitude' => 10.3157,
            'dropoff_longitude' => 123.9254,
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $secondDeliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'current_state' => 'offered',
            'merchant_name' => 'Along The Way Merchant',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.9054,
            'dropoff_latitude' => 10.3157,
            'dropoff_longitude' => 123.9354,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $expiredReference = (string) Str::uuid();
        DB::table('rider_api_offers')->insert([
            'reference' => $expiredReference,
            'rider_id' => $riderId,
            'delivery_id' => $secondDeliveryId,
            'status' => 'expired',
            'expires_at' => now()->addMinutes(15),
            'responded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new RedispatchRiderOffers([$secondDeliveryId]))->handle(app(RiderOfferDispatcher::class));

        $renewedOffer = DB::table('rider_api_offers')->where('delivery_id', $secondDeliveryId)->first();
        $this->assertSame('pending', $renewedOffer->status);
        $this->assertNotSame($expiredReference, $renewedOffer->reference);
        $this->assertNull($renewedOffer->responded_at);
        Bus::assertDispatchedTimes(SendRiderOfferPush::class, 1);
    }

    public function test_active_rider_can_accept_one_compatible_add_on_and_receive_a_multi_stop_route(): void
    {
        Bus::fake([SendRiderOfferPush::class]);
        $token = $this->loginApprovedRider('batch-rider@example.com');
        $riderId = DB::table('rider')->latest('id')->value('id');
        DB::table('rider_api_availability')->updateOrInsert(
            ['rider_id' => $riderId],
            ['state' => 'active_delivery', 'created_at' => now(), 'updated_at' => now()],
        );
        DB::table('rider_api_locations')->insert([
            'rider_id' => $riderId,
            'latitude' => 10.3157,
            'longitude' => 123.8854,
            'recorded_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $firstReference = (string) Str::uuid();
        DB::table('rider_api_deliveries')->insert([
            'reference' => $firstReference,
            'rider_id' => $riderId,
            'current_state' => 'picked_up',
            'merchant_name' => 'First Merchant',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.8854,
            'dropoff_latitude' => 10.3157,
            'dropoff_longitude' => 123.9254,
            'earnings_centavos' => 0,
            'cod_centavos' => 0,
            'accepted_at' => now()->subMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $secondReference = (string) Str::uuid();
        $secondDeliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => $secondReference,
            'legacy_order_id' => 902,
            'current_state' => 'offered',
            'merchant_name' => 'Along The Way Merchant',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.9054,
            'dropoff_latitude' => 10.3157,
            'dropoff_longitude' => 123.9354,
            'earnings_centavos' => 0,
            'cod_centavos' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $order = new Orders;
        $order->id = 902;
        app(RiderOfferDispatcher::class)->dispatchOrder($order);

        $offerReference = DB::table('rider_api_offers')
            ->where('delivery_id', $secondDeliveryId)
            ->where('rider_id', $riderId)
            ->value('reference');
        $this->assertNotNull($offerReference);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/offers/current')
            ->assertOk()
            ->assertJsonPath('offer.offer_type', 'add_on')
            ->assertJsonPath('offer.route_compatible', true)
            ->assertJsonPath('offer.route_impact.resulting_order_count', 2)
            ->assertJsonPath('offer.route_impact.is_add_on', true)
            ->assertJsonMissingPath('offer.route_impact.stops');

        $this->authenticated($token)
            ->postJson("/api/v1/rider/offers/{$offerReference}/accept")
            ->assertOk()
            ->assertJsonPath('delivery.id', $secondReference)
            ->assertJsonPath('delivery.is_batched', true)
            ->assertJsonPath('delivery.order_count', 2);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/deliveries/active')
            ->assertOk()
            ->assertJsonCount(2, 'deliveries')
            ->assertJsonPath('route.is_batched', true)
            ->assertJsonPath('route.order_count', 2)
            ->assertJsonPath('route.stops.0.type', 'pickup');

        $this->assertSame(2, DB::table('rider_api_deliveries')
            ->where('rider_id', $riderId)
            ->whereNotIn('current_state', ['delivered', 'cancelled', 'failed'])
            ->count());
        $this->assertDatabaseHas('rider_api_deliveries', [
            'reference' => $firstReference,
            'order_count' => 2,
            'is_batched' => true,
        ]);

        $thirdDeliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => (string) Str::uuid(),
            'legacy_order_id' => 903,
            'current_state' => 'offered',
            'pickup_latitude' => 10.3157,
            'pickup_longitude' => 123.9154,
            'dropoff_latitude' => 10.3157,
            'dropoff_longitude' => 123.9454,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $thirdOrder = new Orders;
        $thirdOrder->id = 903;
        app(RiderOfferDispatcher::class)->dispatchOrder($thirdOrder);

        $this->assertDatabaseMissing('rider_api_offers', [
            'delivery_id' => $thirdDeliveryId,
            'rider_id' => $riderId,
        ]);
    }

    public function test_rider_status_wallet_overview_and_activity_logs_are_available(): void
    {
        $token = $this->loginApprovedRider();
        $riderId = DB::table('rider')->value('id');

        $this->authenticated($token)
            ->getJson('/api/v1/rider/status')
            ->assertOk()
            ->assertJsonPath('status.is_active', false)
            ->assertJsonPath('status.indicator.color', 'gray');

        $this->authenticated($token)
            ->putJson('/api/v1/rider/status', ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('status.is_active', true)
            ->assertJsonPath('status.indicator.color', 'green')
            ->assertJsonPath('activity_recorded', true);

        $this->authenticated($token)
            ->putJson('/api/v1/rider/status', ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('activity_recorded', false);

        DB::table('rider_api_wallets')->insert([
            'rider_id' => $riderId,
            'available_centavos' => 12345,
            'pending_centavos' => 0,
            'cash_collected_centavos' => 0,
            'amount_owed_centavos' => 0,
            'daily_cod_limit_centavos' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryReference = (string) Str::uuid();
        DB::table('rider_api_deliveries')->insert([
            'reference' => $deliveryReference,
            'rider_id' => $riderId,
            'current_state' => 'delivered',
            'merchant_name' => 'Pahatud Test Store',
            'earnings_centavos' => 8500,
            'cod_centavos' => 0,
            'order_count' => 1,
            'is_batched' => false,
            'accepted_at' => now(),
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_wallet_transactions')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'type' => 'earning',
            'amount_centavos' => 8500,
            'balance_after_centavos' => 12345,
            'description' => 'Delivery earnings',
            'related_type' => 'delivery',
            'related_reference' => $deliveryReference,
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/wallet/balance')
            ->assertOk()
            ->assertJsonPath('balance.amount_centavos', 12345)
            ->assertJsonPath('balance.formatted', '₱123.45');

        $this->authenticated($token)
            ->getJson('/api/v1/rider/overview/today')
            ->assertOk()
            ->assertJsonPath('overview.total_deliveries', 1)
            ->assertJsonPath('overview.completed_deliveries', 1)
            ->assertJsonPath('overview.total_earnings_centavos', 8500);

        $this->authenticated($token)
            ->postJson('/api/v1/rider/activity-logs', ['type' => 'time_out'])
            ->assertOk()
            ->assertJsonPath('status.is_active', false)
            ->assertJsonPath('activity_recorded', true);

        $this->authenticated($token)
            ->getJson('/api/v1/rider/activity-logs')
            ->assertOk()
            ->assertJsonCount(2, 'activity_logs')
            ->assertJsonPath('activity_logs.0.type', 'time_out')
            ->assertJsonPath('activity_logs.1.type', 'time_in');
    }

    private function loginApprovedRider(string $email = 'rider@example.com'): string
    {
        $userId = $this->createUser($email);
        DB::table('rider')->insert([
            'name' => 'Carlo Juan',
            'date_join' => now(),
            'mobile' => '09171234567',
            'active' => true,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->api()
            ->postJson('/api/v1/rider/auth/login', [
                'email' => $email,
                'password' => 'secret-password',
                'device_id' => (string) Str::uuid(),
                'device_name' => 'Test phone',
                'platform' => 'android',
                'app_version' => '1.0.0',
                'push_token' => 'test-push-token-'.$email,
            ])
            ->assertOk()
            ->assertJsonPath('account_status', 'approved')
            ->json('access_token');
    }

    private function createUser(string $email): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Carlo Juan',
            'email' => $email,
            'password' => Hash::make('secret-password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function api(): static
    {
        return $this->withHeader('X-Admin-Request', 'apiRequestHandle001');
    }

    private function authenticated(string $token): static
    {
        return $this->withHeaders([
            'X-Admin-Request' => 'apiRequestHandle001',
            'Authorization' => "Bearer {$token}",
        ]);
    }
}
