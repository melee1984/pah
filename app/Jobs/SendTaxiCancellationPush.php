<?php

namespace App\Jobs;

use App\Services\FirebasePush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class SendTaxiCancellationPush implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $tripId) {}

    public function handle(FirebasePush $push): void
    {
        $customer = DB::table('taxi_trips as trip')
            ->join('users as customer', 'customer.id', '=', 'trip.customer_id')
            ->where('trip.id', $this->tripId)
            ->where('trip.status', 'cancelled')
            ->first(['customer.device_token_food', 'customer.device']);
        $token = trim((string) $customer?->device_token_food);
        if ($token === '') {
            $token = trim((string) $customer?->device);
        }

        if ($token === '') {
            return;
        }

        $push->send($token, 'Taxi ride cancelled', 'Your taxi ride has been cancelled.', [
            'type' => 'taxi_trip_cancelled',
            'trip_id' => $this->tripId,
        ]);
    }
}
