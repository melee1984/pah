<?php

namespace Tests\Feature\Api;

use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CustomerRegistrationTest extends TestCase
{
    private const HEADERS = ['X-Admin-Request' => 'apiRequestHandle001'];

    private int $smsStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.semaphore.enabled' => true,
            'services.semaphore.key' => 'test-key',
            'services.semaphore.otp_url' => 'https://semaphore.test/api/v4/otp',
            'services.semaphore.otp_test_mode' => false,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('mobile')->nullable();
            $table->string('city')->nullable();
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
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake(['semaphore.test/*' => fn () => Http::response([[
            'message_id' => 1,
            'status' => 'Pending',
            'code' => '654321',
        ]], $this->smsStatus)]);
    }

    private function existingCustomer(): void
    {
        (new User)->forceFill([
            'firstname' => 'Mira',
            'email' => 'Mira@Example.com',
            'mobile' => '+63 917 123 4567',
            'password' => Hash::make('secret123'),
        ])->save();
    }

    private function appRegistration(array $overrides = []): array
    {
        return array_merge([
            'firstname' => 'Juan',
            'lastname' => 'Dela Cruz',
            'email' => ' Juan@Example.com ',
            'mobile' => '+63 918 765 4321',
            'city' => 'Davao City',
            'password' => 'pahatud2026',
            'password_confirmation' => 'pahatud2026',
        ], $overrides);
    }

    public function test_app_registration_stores_normalized_details(): void
    {
        $proof = $this->verifyMobile('09187654321');

        $this->postJson('/api/mobile/account/register', $this->appRegistration($proof), self::HEADERS)
            ->assertOk()
            ->assertJsonPath('email', 'juan@example.com')
            ->assertJsonPath('mobile', '09187654321')
            ->assertJsonStructure(['access_token']);

        $user = User::firstWhere('email', 'juan@example.com');
        $this->assertSame('Juan', $user->firstname);
        $this->assertSame('Dela Cruz', $user->lastname);
        $this->assertTrue(Hash::check('pahatud2026', $user->password));
        $this->assertDatabaseCount('customer_otp_challenges', 0);
        $this->postJson('/api/mobile/account/register/verify', [
            'challenge_id' => $proof['challenge_id'],
            'code' => '654321',
        ], self::HEADERS)->assertUnprocessable();
    }

    private function verifyMobile(string $mobile): array
    {
        $challenge = $this->postJson('/api/mobile/account/register/otp', ['mobile' => $mobile], self::HEADERS)
            ->assertStatus(202)
            ->assertJsonMissingPath('code')
            ->json('challenge_id');

        $token = $this->postJson('/api/mobile/account/register/verify', [
            'challenge_id' => $challenge,
            'code' => '654321',
        ], self::HEADERS)->assertOk()->json('verification_token');

        return ['challenge_id' => $challenge, 'verification_token' => $token];
    }

    public function test_registration_requires_valid_verification_for_the_same_mobile(): void
    {
        $this->postJson('/api/mobile/account/register', $this->appRegistration(), self::HEADERS)
            ->assertUnprocessable();

        $proof = $this->verifyMobile('09187654321');
        $this->postJson('/api/mobile/account/register', $this->appRegistration([
            'mobile' => '09181234567',
        ] + $proof), self::HEADERS)->assertUnprocessable();
        $this->postJson('/api/mobile/account/register', $this->appRegistration([
            'verification_token' => str_repeat('a', 80),
        ] + $proof), self::HEADERS)->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);

        $this->travel(16)->minutes();
        $this->postJson('/api/mobile/account/register', $this->appRegistration($proof), self::HEADERS)
            ->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_code_enforces_cooldown_and_attempt_limit(): void
    {
        $challenge = $this->postJson('/api/mobile/account/register/otp', [
            'mobile' => '09187654321',
        ], self::HEADERS)->assertStatus(202)->json('challenge_id');

        $this->postJson('/api/mobile/account/register/otp', [
            'mobile' => '+63 918 765 4321',
        ], self::HEADERS)->assertTooManyRequests();
        Http::assertSentCount(1);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/mobile/account/register/verify', [
                'challenge_id' => $challenge,
                'code' => '111111',
            ], self::HEADERS)->assertUnprocessable();
        }
        $this->postJson('/api/mobile/account/register/verify', [
            'challenge_id' => $challenge,
            'code' => '654321',
        ], self::HEADERS)->assertTooManyRequests();
    }

    public function test_failed_registration_sms_discards_the_challenge(): void
    {
        $this->smsStatus = 503;

        $this->postJson('/api/mobile/account/register/otp', [
            'mobile' => '09187654321',
        ], self::HEADERS)->assertServiceUnavailable()->assertJsonMissingPath('challenge_id');
        $this->assertDatabaseCount('customer_otp_challenges', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_app_registration_rejects_weak_or_invalid_input(): void
    {
        $cases = [
            'password' => ['password' => 'short1', 'password_confirmation' => 'short1'],
            'password ' => ['password' => 'lettersonly', 'password_confirmation' => 'lettersonly'],
            'password  ' => ['password' => '12345678', 'password_confirmation' => '12345678'],
            'password   ' => ['password_confirmation' => 'different1'],
            'email' => ['email' => 'not-an-email'],
            'mobile' => ['mobile' => '12345'],
            'firstname' => ['firstname' => '<script>'],
        ];

        foreach ($cases as $field => $overrides) {
            $this->postJson('/api/mobile/account/register', $this->appRegistration($overrides), self::HEADERS)
                ->assertJsonPath('status', 0)
                ->assertJsonValidationErrorFor(trim($field), 'message');
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_email_and_mobile_must_be_unused_in_any_format(): void
    {
        $this->existingCustomer();

        $this->postJson('/api/mobile/account/register', $this->appRegistration([
            'email' => 'MIRA@example.com',
        ]), self::HEADERS)->assertJsonValidationErrorFor('email', 'message');

        $this->postJson('/api/mobile/account/register', $this->appRegistration([
            'mobile' => '0917-123-4567',
        ]), self::HEADERS)->assertJsonValidationErrorFor('mobile', 'message');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_app_customer_can_login_with_registered_mobile_and_password(): void
    {
        $this->existingCustomer();

        $this->postJson('/api/mobile/account/login', [
            'login' => '0917-123-4567',
            'password' => 'secret123',
        ], self::HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('email', 'Mira@Example.com')
            ->assertJsonStructure(['access_token']);
    }

    public function test_quick_app_registration_is_validated(): void
    {
        $payload = [
            'fullname' => 'Ana Reyes',
            'email' => 'ana@example.com',
            'mobile' => '09171112222',
            'password' => 'weak',
        ];

        $this->postJson('/api/mobile/account/registration/mobile/submit', $payload, self::HEADERS)
            ->assertJsonPath('status', 0)
            ->assertJsonPath('message', 'Your password must be at least 8 characters.');

        $this->postJson('/api/mobile/account/registration/mobile/submit', [
            'password' => 'strongpass9',
        ] + $payload, self::HEADERS)->assertUnprocessable();

        $this->postJson('/api/mobile/account/registration/mobile/submit', [
            'password' => 'strongpass9',
        ] + $this->verifyMobile($payload['mobile']) + $payload, self::HEADERS)
            ->assertOk()
            ->assertJsonPath('mobile', '09171112222');
    }

    public function test_web_registration_saves_the_password_the_customer_chose(): void
    {
        $this->postJson('/api/register/submit', [
            'firstname' => 'Lea',
            'lastname' => 'Garcia',
            'email' => 'lea@example.com',
            'mobile' => '09175556666',
            'password' => 'mypassword7',
        ])->assertOk()->assertJsonPath('status', 1);

        $user = User::firstWhere('email', 'lea@example.com');
        $this->assertTrue(Hash::check('mypassword7', $user->password));
        $this->assertFalse(Hash::check('admin123', $user->password));
    }

    public function test_web_registration_rejects_invalid_input(): void
    {
        $this->postJson('/api/register/submit', [
            'firstname' => 'Lea',
            'lastname' => 'Garcia',
            'email' => 'lea',
            'mobile' => '555',
            'password' => 'abc',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'mobile', 'password']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/mobile/account/register', $this->appRegistration([
                'email' => "user{$i}@example.com",
                'mobile' => '0917000000'.$i,
            ]), self::HEADERS);
        }

        $this->postJson('/api/mobile/account/register', $this->appRegistration(), self::HEADERS)
            ->assertStatus(429);
    }
}
