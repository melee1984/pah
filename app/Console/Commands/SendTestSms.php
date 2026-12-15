<?php

namespace App\Console\Commands;

use App\Services\CustomerOtpService;
use App\Services\SemaphoreSms;
use App\Services\SmsDeliveryException;
use Illuminate\Console\Command;
use Throwable;

class SendTestSms extends Command
{
    protected $signature = 'sms:send-test
        {number=09162986547 : Philippine mobile number that will receive the test SMS}
        {--message=This is a test SMS from Pahatud. : Test message to send}';

    protected $description = 'Send a test SMS through the configured Semaphore account';

    public function handle(SemaphoreSms $sms): int
    {
        $number = CustomerOtpService::normalizePhilippineMobile((string) $this->argument('number'));

        if ($number === null) {
            $this->error('Enter a valid Philippine mobile number, such as 09171234567 or +639171234567.');

            return self::FAILURE;
        }

        $message = trim((string) $this->option('message'));

        if ($message === '') {
            $this->error('The test message cannot be empty.');

            return self::FAILURE;
        }

        if (! $sms->isConfigured()) {
            $this->error('Semaphore SMS is not configured. Check SEMAPHORE_ENABLED and SEMAPHORE_API_KEY.');

            return self::FAILURE;
        }

        try {
            $sms->send($number, $message);
        } catch (SmsDeliveryException $exception) {
            $this->error('The test SMS was not accepted: '.$exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('The test SMS could not be sent. Check the application log for details.');

            return self::FAILURE;
        }

        $this->info("Semaphore accepted the test SMS for {$number}.");

        return self::SUCCESS;
    }
}
