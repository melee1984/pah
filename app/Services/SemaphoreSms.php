<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Sends SMS through Semaphore (https://semaphore.co/docs).
 *
 * One-time codes go through the dedicated OTP route (priority delivery, not
 * rate limited); notices go through the regular messages route. Every send
 * counts against a rolling 24-hour budget so a scripted attack on the auth
 * endpoints cannot drain the account's credits.
 */
class SemaphoreSms
{
    private const BUDGET_KEY = 'semaphore:sms-budget';

    private const BUDGET_WINDOW_SECONDS = 86400;

    /** True when SMS can be sent: enabled, keyed, and within the daily budget. */
    public function isAvailable(): bool
    {
        return $this->isConfigured()
            && ! RateLimiter::tooManyAttempts(self::BUDGET_KEY, $this->dailyLimit());
    }

    public function isConfigured(): bool
    {
        return filter_var(config('services.semaphore.enabled', true), FILTER_VALIDATE_BOOLEAN)
            && (bool) config('services.semaphore.key');
    }

    public function isOtpAvailable(): bool
    {
        return $this->usesTestOtp() || $this->isAvailable();
    }

    private function usesTestOtp(): bool
    {
        return app()->environment('local', 'testing', 'development')
            && filter_var(config('services.semaphore.otp_test_mode', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Sends a one-time code. [template] must contain "{otp}". Returns the
     * code the recipient actually received: Semaphore is asked to use [code],
     * but whatever it reports back is authoritative, so the stored hash always
     * matches the SMS.
     *
     * @throws SmsDeliveryException
     */
    public function sendOtp(string $number, string $template, string $code): string
    {
        if ($this->usesTestOtp()) {
            return '123456';
        }

        $first = $this->post(config('services.semaphore.otp_url'), [
            'number' => $number,
            'message' => $template,
            'code' => $code,
        ]);

        $delivered = isset($first['code']) ? (string) $first['code'] : $code;
        if (! preg_match('/^\d{6}$/', $delivered)) {
            throw new SmsDeliveryException('Semaphore returned an unusable OTP code.');
        }

        return $delivered;
    }

    /**
     * Sends a regular message.
     *
     * @throws SmsDeliveryException
     */
    public function send(string $number, string $message): void
    {
        $this->post(config('services.semaphore.url'), [
            'number' => $number,
            'message' => $message,
        ]);
    }

    /** @return array<string, mixed> the first message record Semaphore returned */
    private function post(string $url, array $payload): array
    {
        if (! $this->isAvailable()) {
            throw new SmsDeliveryException('SMS is not configured or the daily SMS budget is used up.');
        }

        RateLimiter::hit(self::BUDGET_KEY, self::BUDGET_WINDOW_SECONDS);

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout((int) config('services.semaphore.timeout', 10))
                ->post($url, $payload + [
                    'apikey' => config('services.semaphore.key'),
                    'sendername' => config('services.semaphore.sender'),
                ]);
        } catch (Throwable $exception) {
            throw new SmsDeliveryException('Semaphore could not be reached.', 0, $exception);
        }

        return $this->acceptedMessage($response);
    }

    /**
     * Semaphore answers with a list of message records; anything else (an
     * error object, a non-2xx status, a "Failed" record) is a failed send.
     * The body is never logged because it repeats the message and its code.
     */
    private function acceptedMessage(Response $response): array
    {
        $json = $response->json();
        $first = is_array($json) && array_is_list($json) ? ($json[0] ?? null) : $json;

        if (
            ! $response->successful()
            || ! is_array($first)
            || ! isset($first['message_id'])
            || strcasecmp((string) ($first['status'] ?? ''), 'failed') === 0
        ) {
            throw new SmsDeliveryException("Semaphore rejected the SMS (HTTP {$response->status()}).");
        }

        return $first;
    }

    private function dailyLimit(): int
    {
        return max(0, (int) config('services.semaphore.daily_limit', 500));
    }
}
