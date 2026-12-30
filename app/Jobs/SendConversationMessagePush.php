<?php

namespace App\Jobs;

use App\Services\BookingConversations;
use App\Services\FirebasePush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Tells the other side of a food or ride booking about a new chat message. */
class SendConversationMessagePush implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $messageId) {}

    public function handle(FirebasePush $push): void
    {
        $message = DB::table('rider_api_messages')->where('id', $this->messageId)->whereNull('read_at')->first();
        $conversation = $message
            ? DB::table('rider_api_conversations')->where('id', $message->conversation_id)
                ->whereIn('type', BookingConversations::CUSTOMER_TYPES)->first()
            : null;
        if (! $conversation) {
            return;
        }

        $toRider = $message->sender_type === 'customer';
        $tokens = $toRider ? $this->riderTokens($conversation->rider_id) : $this->customerTokens($conversation);

        foreach ($tokens as $token) {
            try {
                $push->send(
                    $toRider ? Crypt::decryptString($token) : $token,
                    $toRider ? 'New message from your customer' : 'New message from your rider',
                    Str::limit($message->body, 120),
                    [
                        'type' => 'conversation_message',
                        'conversation_id' => $conversation->reference,
                        'booking_type' => $conversation->type === BookingConversations::TYPE_RIDE ? 'ride' : 'food',
                    ],
                );
            } catch (Throwable $exception) {
                Log::warning('Conversation message push failed.', [
                    'message_id' => $message->id,
                    'recipient' => $toRider ? 'rider' : 'customer',
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /** @return list<string> encrypted tokens */
    private function riderTokens(int $riderId): array
    {
        return DB::table('rider_api_devices')
            ->where('rider_id', $riderId)
            ->whereNull('revoked_at')
            ->whereNotNull('push_token')
            ->where('push_token', '!=', '')
            ->pluck('push_token')
            ->all();
    }

    /** @return list<string> */
    private function customerTokens(object $conversation): array
    {
        if ($conversation->type === BookingConversations::TYPE_RIDE) {
            $customerId = DB::table('taxi_trips')->where('id', $conversation->delivery_reference)->value('customer_id');
        } else {
            $delivery = DB::table('rider_api_deliveries')->where('reference', $conversation->delivery_reference)
                ->first(['legacy_order_id', 'legacy_booking_id']);
            $customerId = match (true) {
                $delivery?->legacy_order_id !== null => DB::table('order')
                    ->where('id', $delivery->legacy_order_id)->value('user_id'),
                $delivery?->legacy_booking_id !== null => DB::table('bookings')
                    ->where('id', $delivery->legacy_booking_id)->value('user_id'),
                default => null,
            };
        }
        $customer = $customerId
            ? DB::table('users')->where('id', $customerId)->first(['device_token_food', 'device'])
            : null;
        $token = trim((string) $customer?->device_token_food) ?: trim((string) $customer?->device);

        return $token === '' ? [] : [$token];
    }
}
