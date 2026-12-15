<?php

namespace Tests\Feature;

use App\SmsNotification;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class SmsNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.semaphore.enabled' => true,
            'services.semaphore.url' => 'https://semaphore.test/api/v4/messages',
            'services.semaphore.key' => 'key-from-env',
            'services.semaphore.sender' => 'PahatudFood',
            'services.semaphore.alert_number' => '09170000000',
        ]);
        Http::fake(['semaphore.test/*' => Http::response([['message_id' => 1, 'status' => 'Queued']])]);
    }

    public function test_order_sms_uses_the_key_from_env(): void
    {
        $this->assertTrue(SmsNotification::sendCompleteOrder('+63 917 123 4567', '48213'));

        Http::assertSent(fn ($request) => $request['apikey'] === 'key-from-env'
            && $request['number'] === '09171234567'
            && str_contains($request['message'], '48213'));
    }

    public function test_booking_alert_goes_to_the_configured_number_only(): void
    {
        $this->assertTrue(SmsNotification::sendNewOrder());
        Http::assertSent(fn ($request) => $request['number'] === '09170000000');

        config(['services.semaphore.alert_number' => null]);
        $this->assertFalse(SmsNotification::sendNewOrder());
        Http::assertSentCount(1);
    }

    public function test_a_failed_sms_does_not_break_the_caller(): void
    {
        config(['services.semaphore.key' => null]);

        $this->assertFalse(SmsNotification::sendCompleteOrder('09171234567', '48213'));
        Http::assertNothingSent();
    }

    public function test_sms_test_command_sends_to_its_default_number(): void
    {
        $this->artisan('sms:send-test')
            ->expectsOutput('Semaphore accepted the test SMS for 09162986547.')
            ->assertSuccessful();

        Http::assertSent(fn ($request) => $request['number'] === '09162986547'
            && $request['message'] === 'This is a test SMS from Pahatud.');
    }

    public function test_sms_test_command_rejects_an_invalid_number(): void
    {
        $this->artisan('sms:send-test', ['number' => 'not-a-number'])
            ->expectsOutputToContain('Enter a valid Philippine mobile number')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_no_api_key_is_hardcoded_in_the_source(): void
    {
        $files = Finder::create()->files()->name('*.php')
            ->in([app_path(), config_path(), base_path('routes')]);

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression(
                "/['\"]apikey['\"]\\s*=>\\s*['\"][0-9a-f]{20,}['\"]/i",
                $file->getContents(),
                "{$file->getRelativePathname()} contains a hardcoded API key; read it from config instead.",
            );
        }
    }
}
