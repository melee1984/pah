<?php

namespace Tests\Feature\Api;

use App\Mail\CustomerVerificationCodeMail;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CustomerAccountRecoveryTest extends TestCase
{
    private const HEADERS = ['X-Admin-Request' => 'apiRequestHandle001'];

    /** What the fake Semaphore answers; tests may replace it. */
    private ?\Closure $semaphoreReply = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.semaphore.enabled' => true,
            'services.semaphore.url' => 'https://semaphore.test/api/v4/messages',
            'services.semaphore.otp_url' => 'https://semaphore.test/api/v4/otp',
            'services.semaphore.daily_limit' => 500,
            'services.semaphore.per_destination_hourly' => 5,
            'services.semaphore.per_destination_daily' => 10,
            'services.semaphore.key' => 'test-key',
            'services.semaphore.sender' => 'PahatudFood',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->string('email')->unique();
            $table->string('mobile')->nullable();
            $table->string('password')->default('');
            $table->string('avatar')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('api_token')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('cart', function (Blueprint $table) {
            $table->id();
            $table->string('session_id');
            $table->string('ip_address')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_09_000001_create_customer_otp_challenges_table.php'))->up();

        Mail::fake();
        // Semaphore answers with a list of message records; the OTP route
        // echoes the code it delivered.
        $this->semaphoreReply = fn ($request) => [[
            'message_id' => 1,
            'status' => 'Pending',
            'code' => $request['code'] ?? null,
        ]];
        Http::fake(['semaphore.test/*' => fn ($request) => Http::response(($this->semaphoreReply)($request))]);
    }

    private function customer(array $overrides = []): User
    {
        $user = new User;
        $user->forceFill(array_merge([
            'firstname' => 'Mira',
            'lastname' => 'Santos',
            'email' => 'mira@example.com',
            'mobile' => '+63 917 123 4567',
            'password' => Hash::make('oldsecret1'),
            'api_token' => 'old-token',
        ], $overrides))->save();

        return $user;
    }

    private function sentEmailCode(): string
    {
        $code = null;
        Mail::assertSent(CustomerVerificationCodeMail::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    private function sentSmsCode(): string
    {
        $otpRequests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/otp'));
        $request = $otpRequests->last()[0];
        $this->assertStringContainsString('{otp}', $request['message']);

        return $request['code'];
    }

    public function test_password_can_be_reset_with_an_emailed_code(): void
    {
        $user = $this->customer();

        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => ' Mira@Example.com ',
        ], self::HEADERS)
            ->assertStatus(202)
            ->assertJsonPath('expires_in_seconds', 600)
            ->assertJsonPath('resend_after_seconds', 60)
            ->json('challenge_id');

        $token = $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->sentEmailCode(),
        ], self::HEADERS)->assertOk()->json('verification_token');

        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'mira@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'newsecret1',
        ], self::HEADERS)->assertOk()->assertJsonPath('status', 1);

        $user->refresh();
        $this->assertTrue(Hash::check('newsecret1', $user->password));
        $this->assertNull($user->api_token, 'Existing sessions are signed out.');
        $this->assertDatabaseCount('customer_otp_challenges', 0);

        // The token is single use.
        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'mira@example.com',
            'password' => 'another12',
            'password_confirmation' => 'another12',
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_unknown_email_gets_the_same_response_but_no_email(): void
    {
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'nobody@example.com',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        Mail::assertNothingSent();

        $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => '123456',
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_wrong_codes_are_limited_to_five_attempts(): void
    {
        $this->customer();
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'mira@example.com',
        ], self::HEADERS)->json('challenge_id');
        $code = $this->sentEmailCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/mobile/account/password/verify', [
                'challenge_id' => $challengeId,
                'code' => $wrong,
            ], self::HEADERS)
                ->assertStatus(422)
                ->assertJsonPath('message', 'The verification code is incorrect.');
        }

        // Even the right code is refused once the attempts are used up.
        $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ], self::HEADERS)->assertStatus(429);
    }

    public function test_codes_cannot_be_resent_during_the_cooldown(): void
    {
        $this->customer();
        $payload = ['email' => 'mira@example.com'];

        $this->postJson('/api/mobile/account/password/forgot', $payload, self::HEADERS)->assertStatus(202);
        $this->postJson('/api/mobile/account/password/forgot', $payload, self::HEADERS)
            ->assertStatus(429)
            ->assertJsonPath('status', 0);

        $this->travel(61)->seconds();
        $this->postJson('/api/mobile/account/password/forgot', $payload, self::HEADERS)->assertStatus(202);
    }

    public function test_expired_codes_are_rejected(): void
    {
        $this->customer();
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'mira@example.com',
        ], self::HEADERS)->json('challenge_id');
        $code = $this->sentEmailCode();

        $this->travel(11)->minutes();

        $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_reset_requires_a_valid_token_and_matching_passwords(): void
    {
        $this->customer();
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'mira@example.com',
        ], self::HEADERS)->json('challenge_id');
        $token = $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->sentEmailCode(),
        ], self::HEADERS)->json('verification_token');

        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => 'forged-token',
            'email' => 'mira@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'newsecret1',
        ], self::HEADERS)->assertStatus(422);

        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'mira@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'different',
        ], self::HEADERS)->assertStatus(422);

        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'someone-else@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'newsecret1',
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_customer_can_sign_in_with_an_sms_code(): void
    {
        $user = $this->customer();

        $challengeId = $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '09171234567',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        Http::assertSent(fn ($request) => $request['number'] === '09171234567'
            && $request['apikey'] === 'test-key');
        $code = $this->sentSmsCode();

        $response = $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09171234567',
            'code' => $code,
        ], self::HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('email', 'mira@example.com')
            ->assertJsonPath('firstname', 'Mira')
            ->assertJsonStructure(['access_token', 'session_id']);

        $this->assertSame($response->json('access_token'), $user->refresh()->api_token);
        $this->assertDatabaseHas('cart', ['user_id' => $user->id]);

        // The code cannot be reused.
        $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09171234567',
            'code' => $code,
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_local_sms_test_mode_accepts_the_fixed_code_without_contacting_semaphore(): void
    {
        $this->app->instance('env', 'local');
        config([
            'services.semaphore.otp_test_mode' => true,
            'services.semaphore.key' => null,
        ]);
        $this->customer();

        $challengeId = $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '09171234567',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09171234567',
            'code' => '123456',
        ], self::HEADERS)->assertOk();

        Http::assertNothingSent();
    }

    public function test_production_ignores_the_sms_test_mode_setting(): void
    {
        $this->app->instance('env', 'production');
        config(['services.semaphore.otp_test_mode' => true]);
        $this->customer();

        $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '09171234567',
        ], self::HEADERS)->assertStatus(202);

        Http::assertSentCount(1);
    }

    public function test_phone_code_is_bound_to_the_number_it_was_sent_to(): void
    {
        $this->customer();
        $this->customer(['email' => 'other@example.com', 'mobile' => '09181112222']);

        $challengeId = $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '+639171234567',
        ], self::HEADERS)->json('challenge_id');

        $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09181112222',
            'code' => $this->sentSmsCode(),
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_unknown_number_gets_the_same_response_but_no_sms(): void
    {
        $challengeId = $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '09990001111',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        Http::assertNothingSent();

        $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09990001111',
            'code' => '123456',
        ], self::HEADERS)->assertStatus(422);
    }

    public function test_phone_sign_in_rejects_invalid_and_shared_numbers(): void
    {
        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '12345'], self::HEADERS)
            ->assertStatus(422);

        $this->customer();
        $this->customer(['email' => 'twin@example.com', 'mobile' => '09171234567']);

        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '9171234567'], self::HEADERS)
            ->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_phone_sign_in_reports_a_missing_sms_provider(): void
    {
        config(['services.semaphore.key' => null]);
        $this->customer();

        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09171234567'], self::HEADERS)
            ->assertStatus(503);
    }

    public function test_password_reset_tells_the_owner_by_sms(): void
    {
        $this->customer();
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'mira@example.com',
        ], self::HEADERS)->json('challenge_id');
        $token = $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->sentEmailCode(),
        ], self::HEADERS)->json('verification_token');

        $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'mira@example.com',
            'password' => 'newsecret1',
            'password_confirmation' => 'newsecret1',
        ], self::HEADERS)->assertOk();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages')
            && $request['number'] === '09171234567'
            && str_contains($request['message'], 'password was just changed'));
    }

    public function test_sms_reset_endpoint_does_not_exist(): void
    {
        $this->postJson('/api/mobile/account/password/forgot/sms', ['mobile' => '09171234567'], self::HEADERS)
            ->assertNotFound();
    }

    public function test_reset_rejects_short_and_unchanged_passwords(): void
    {
        $this->customer();
        $challengeId = $this->postJson('/api/mobile/account/password/forgot', [
            'email' => 'mira@example.com',
        ], self::HEADERS)->json('challenge_id');
        $token = $this->postJson('/api/mobile/account/password/verify', [
            'challenge_id' => $challengeId,
            'code' => $this->sentEmailCode(),
        ], self::HEADERS)->json('verification_token');
        $reset = fn (string $password) => $this->postJson('/api/mobile/account/password/reset', [
            'challenge_id' => $challengeId,
            'verification_token' => $token,
            'email' => 'mira@example.com',
            'password' => $password,
            'password_confirmation' => $password,
        ], self::HEADERS);

        $reset('short1')->assertStatus(422)
            ->assertJsonPath('message', 'Your password must be at least 8 characters.');
        $reset('lettersonly')->assertStatus(422);
        $reset('oldsecret1')->assertStatus(422);
        $reset('brandnew99')->assertOk();
    }

    public function test_the_code_semaphore_reports_is_the_one_accepted(): void
    {
        $this->customer();
        $this->semaphoreReply = fn () => [['message_id' => 7, 'status' => 'Pending', 'code' => 424242]];

        $challengeId = $this->postJson('/api/mobile/account/phone/otp', [
            'mobile' => '09171234567',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        $this->postJson('/api/mobile/account/phone/login', [
            'challenge_id' => $challengeId,
            'mobile' => '09171234567',
            'code' => '424242',
        ], self::HEADERS)->assertOk();
    }

    public function test_a_rejected_sms_discards_the_challenge(): void
    {
        $this->customer();
        $this->semaphoreReply = fn () => [['message_id' => 9, 'status' => 'Failed']];

        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09171234567'], self::HEADERS)
            ->assertStatus(503);
        $this->assertDatabaseCount('customer_otp_challenges', 0);
    }

    public function test_each_number_has_an_hourly_cap_whether_or_not_it_is_registered(): void
    {
        $this->customer();

        foreach (['09171234567', '09990001111'] as $mobile) {
            for ($i = 0; $i < 5; $i++) {
                $this->postJson('/api/mobile/account/phone/otp', ['mobile' => $mobile], self::HEADERS)
                    ->assertStatus(202);
                $this->travel(61)->seconds();
            }
            $this->postJson('/api/mobile/account/phone/otp', ['mobile' => $mobile], self::HEADERS)
                ->assertStatus(429)
                ->assertJsonPath('status', 0);

            $this->travel(11)->minutes(); // clear the per-IP route throttle
        }
    }

    public function test_sms_stops_for_everyone_once_the_daily_budget_is_spent(): void
    {
        config(['services.semaphore.daily_limit' => 1]);
        $this->customer();

        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09171234567'], self::HEADERS)
            ->assertStatus(202);

        $this->travel(61)->seconds();
        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09171234567'], self::HEADERS)
            ->assertStatus(503);
        // Unknown numbers get the same answer, so the budget leaks nothing.
        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09990001111'], self::HEADERS)
            ->assertStatus(503);
        Http::assertSentCount(1);
    }

    public function test_sms_can_be_switched_off(): void
    {
        config(['services.semaphore.enabled' => false]);
        $this->customer();

        $this->postJson('/api/mobile/account/phone/otp', ['mobile' => '09171234567'], self::HEADERS)
            ->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_endpoints_require_the_app_request_header(): void
    {
        $this->postJson('/api/mobile/account/password/forgot', ['email' => 'mira@example.com'])
            ->assertStatus(403);
    }
}
