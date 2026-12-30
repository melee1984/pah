<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RiderEarningsReportTest extends TestCase
{
    use RefreshDatabase;

    private const REPORT = '/api/v1/rider/reports/earnings';

    public function test_report_counts_deliveries_and_rides_and_what_the_rider_kept(): void
    {
        [$token, $rider] = $this->loginApprovedRider();
        $this->delivery($rider, '2026-12-10 23:59:00', 10000, commission: 2000);
        $this->delivery($rider, '2026-12-11 00:00:00', 5000);
        $this->delivery($rider, '2026-12-10 12:00:00', 9900, state: 'cancelled');
        $this->delivery($rider + 1, '2026-12-10 12:00:00', 7700);
        $this->ride($rider, '2026-12-10 08:00:00', 'completed');
        $this->ride($rider, '2026-12-10 09:00:00', 'cancelled');

        $this->withHeaders($this->riderHeaders($token))
            ->getJson(self::REPORT.'?from=2026-12-10&to=2026-12-10')->assertOk()
            ->assertJsonPath('deliveries', ['count' => 1, 'gross_centavos' => 10000, 'commission_centavos' => 2000, 'earnings_centavos' => 8000])
            ->assertJsonPath('rides', ['count' => 1, 'gross_centavos' => 9500, 'commission_centavos' => 1900, 'earnings_centavos' => 7600])
            ->assertJsonPath('total', ['count' => 2, 'earnings_centavos' => 15600])
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.type', 'delivery')
            ->assertJsonPath('items.1.from', 'Pickup');

        $this->withHeaders($this->riderHeaders($token))->getJson(self::REPORT)->assertOk()
            ->assertJsonPath('total', ['count' => 3, 'earnings_centavos' => 20600]);
        $this->withHeaders($this->riderHeaders($token))->getJson(self::REPORT.'?from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertJsonPath('total', ['count' => 0, 'earnings_centavos' => 0])->assertJsonPath('items', []);
        $this->withHeaders($this->riderHeaders($token))
            ->getJson(self::REPORT.'?from=2026-12-10&to=2026-12-09')->assertUnprocessable();
    }

    private function delivery(int $rider, string $at, int $earnings, int $commission = 0, string $state = 'delivered'): void
    {
        $reference = (string) Str::uuid();
        DB::table('rider_api_deliveries')->insert([
            'reference' => $reference, 'rider_id' => $rider, 'current_state' => $state, 'merchant_name' => 'Test store',
            'earnings_centavos' => $earnings, 'completed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        if ($commission > 0) {
            DB::table('rider_api_wallet_transactions')->insert([
                'reference' => (string) Str::uuid(), 'rider_id' => $rider, 'type' => 'pahatud_commission',
                'amount_centavos' => -$commission, 'balance_after_centavos' => 0, 'description' => 'Commission',
                'related_type' => 'delivery', 'related_reference' => $reference,
                'occurred_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    private function ride(int $rider, string $at, string $status): void
    {
        $quote = (string) Str::uuid();
        DB::table('taxi_quotes')->insert([
            'id' => $quote, 'customer_id' => 1, 'fare_centavos' => 9500, 'earnings_centavos' => 7600, 'expires_at' => $at,
            'route' => json_encode(['pickup' => ['label' => 'Pickup'], 'destination' => ['label' => 'Destination']]),
        ]);
        DB::table('taxi_trips')->insert([
            'id' => (string) Str::uuid(), 'quote_id' => $quote, 'customer_id' => 1, 'rider_id' => $rider,
            'status' => $status, 'search_deadline' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    /**
     * @return array{string, int}
     */
    private function loginApprovedRider(): array
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Top Up Rider',
            'email' => 'top-up-rider@example.com',
            'password' => Hash::make('secret-password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $riderId = DB::table('rider')->insertGetId([
            'name' => 'Top Up Rider',
            'date_join' => now(),
            'mobile' => '09171234567',
            'active' => true,
            'is_active' => true,
            'approved_at' => now(),
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_wallets')->insert([
            'rider_id' => $riderId,
            'credit_amount' => 0,
            'credit_points' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = $this->withHeader('X-Admin-Request', 'apiRequestHandle001')
            ->postJson('/api/v1/rider/auth/login', [
                'email' => 'top-up-rider@example.com',
                'password' => 'secret-password',
                'device_id' => (string) Str::uuid(),
                'platform' => 'android',
            ])
            ->assertOk()
            ->json('access_token');

        return [$token, $riderId];
    }

    /**
     * @return array<string, string>
     */
    private function riderHeaders(string $token): array
    {
        return [
            'X-Admin-Request' => 'apiRequestHandle001',
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
    }
}
