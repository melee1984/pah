<?php

namespace App\Jobs;

use App\Services\FirebaseRiderPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTaxiOfferPush implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $offerId) {}

    public function handle(FirebaseRiderPush $push): void
    {
        $offer = DB::table('taxi_offers as offer')
            ->join('taxi_trips as trip', 'trip.id', '=', 'offer.trip_id')
            ->join('taxi_driver_availability as availability', 'availability.rider_id', '=', 'offer.rider_id')
            ->where('offer.id', $this->offerId)
            ->where('offer.status', 'pending')
            ->where('offer.expires_at', '>', now())
            ->where('trip.status', 'searching')
            ->where('trip.search_deadline', '>', now())
            ->where('availability.online', true)
            ->first(['offer.rider_id', 'offer.trip_id', 'offer.expires_at']);

        if (! $offer) {
            return;
        }

        $expiresAt = Carbon::parse($offer->expires_at);
        $devices = DB::table('rider_api_devices')
            ->where('rider_id', $offer->rider_id)
            ->whereNull('revoked_at')
            ->whereNotNull('push_token')
            ->where('push_token', '!=', '')
            ->get(['id', 'push_token']);

        foreach ($devices as $device) {
            try {
                $push->send(
                    Crypt::decryptString($device->push_token),
                    'New taxi ride offer',
                    'A ride is available. Open the rider app to review the offer.',
                    [
                        'type' => 'taxi_offer',
                        'offer_id' => $this->offerId,
                        'trip_id' => $offer->trip_id,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                    $expiresAt,
                );
            } catch (Throwable $exception) {
                Log::warning('Taxi offer push failed.', [
                    'offer_id' => $this->offerId,
                    'device_id' => $device->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
