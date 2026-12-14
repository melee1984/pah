<?php

namespace App;

use App\Services\CustomerOtpService;
use App\Services\SemaphoreSms;
use App\Services\SmsDeliveryException;
use Illuminate\Database\Eloquent\Model;

/**
 * Order-related SMS. Sent through SemaphoreSms, so the API key comes from
 * SEMAPHORE_API_KEY in .env and every message counts toward the daily SMS
 * budget. Never put an API key or phone number in this file.
 */
class SmsNotification extends Model
{
    /** Sends the checkout confirmation code to the customer. */
    public static function sendCompleteOrder($mobile, $code): bool
    {
        $number = CustomerOtpService::normalizePhilippineMobile((string) $mobile) ?? (string) $mobile;

        return self::deliver($number, "Your One Time Pin (OTP) is {$code}. Please use this code to complete your order.");
    }

    /** Alerts staff (SEMAPHORE_ALERT_NUMBER) that a new booking came in. */
    public static function sendNewOrder(): bool
    {
        $number = config('services.semaphore.alert_number');
        if (! $number) {
            return false;
        }

        return self::deliver($number, 'Dashboard Update Trigger. Please check.');
    }

    /** Best effort, as before: a failed SMS must not break checkout or booking. */
    private static function deliver(string $number, string $message): bool
    {
        try {
            app(SemaphoreSms::class)->send($number, $message);

            return true;
        } catch (SmsDeliveryException $exception) {
            report($exception);

            return false;
        }
    }
}
