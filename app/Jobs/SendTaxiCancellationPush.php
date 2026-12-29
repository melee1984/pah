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
        $token = DB::table('taxi_trips as trip')
            ->join('users as customer', 'customer.id', '=', 'trip.customer_id')
            ->where('trip.id', $this->tripId)
            ->where('trip.status', 'cancelled')
            ->value('customer.device_token_food');

        if (! is_string($token) || trim($token) === '') {
            return;
        }

        $push->send(trim($token), 'Taxi ride cancelled', 'Your taxi ride has been cancelled.', [
            'type' => 'taxi_trip_cancelled',
            'trip_id' => $this->tripId,
        ]);
    }
}
