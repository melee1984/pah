<?php

namespace App\Services;

use App\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chats between a rider and the other side of a booking.
 *
 * `delivery_reference` holds the reference of the booking: a rider_api_deliveries
 * reference for food, or a taxi_trips id when the type is `ride`.
 */
class BookingConversations
{
    public const TYPE_RIDE = 'ride';

    /** Conversations that have the customer on the other side. */
    public const CUSTOMER_TYPES = ['customer', self::TYPE_RIDE];

    private const ACTIVE_RIDE_STATUSES = ['assigned', 'arrived', 'in_progress'];

    private const FINISHED_DELIVERY_STATES = ['delivered', 'cancelled', 'failed'];

    /** Opens the chat for a ride. Call it in the transaction that assigns the rider. */
    public function startRide(string $tripId, int $riderId): void
    {
        DB::table('rider_api_conversations')->insert([
            'reference' => (string) Str::uuid(),
            'rider_id' => $riderId,
            'type' => self::TYPE_RIDE,
            'delivery_reference' => $tripId,
            'subject' => 'Motor Taxi passenger',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The chat of a ride as the ride screens need it.
     *
     * @return array{conversation_id: ?string, unread_messages: int}
     */
    public function rideSummary(object $trip, string $viewer): array
    {
        $conversation = $trip->rider_id === null ? null : DB::table('rider_api_conversations')
            ->where('type', self::TYPE_RIDE)
            ->where('delivery_reference', $trip->id)
            ->where('rider_id', $trip->rider_id)
            ->first();

        return [
            'conversation_id' => $conversation?->reference,
            'unread_messages' => $conversation
                ? (int) ($this->activity([$conversation->id], $viewer)->get($conversation->id)?->unread ?? 0)
                : 0,
        ];
    }

    /** Whether the booking is still going, so both sides may write. */
    public function isOpen(object $conversation): bool
    {
        return $this->canMessage($conversation, $this->bookings(collect([$conversation])));
    }

    /**
     * @param  Collection<int, object>  $conversations
     * @param  'rider'|'customer'  $viewer
     * @return Collection<int, array<string, mixed>>
     */
    public function present(Collection $conversations, string $viewer): Collection
    {
        if ($conversations->isEmpty()) {
            return collect();
        }

        $bookings = $this->bookings($conversations);
        $activity = $this->activity($conversations->pluck('id')->all(), $viewer);
        $lastMessages = DB::table('rider_api_messages')
            ->whereIn('id', $activity->pluck('last_id')->all())->get()->keyBy('conversation_id');
        $riders = DB::table('rider')
            ->whereIn('id', $conversations->pluck('rider_id')->unique()->all())->pluck('name', 'id');

        return $conversations->map(function (object $conversation) use (
            $viewer, $bookings, $activity, $lastMessages, $riders,
        ) {
            $booking = $bookings->get($conversation->delivery_reference);
            $ride = $conversation->type === self::TYPE_RIDE;
            $withCustomer = in_array($conversation->type, self::CUSTOMER_TYPES, true);
            $customerName = trim((string) $booking?->customer_name);
            $last = $lastMessages->get($conversation->id);

            return [
                'id' => $conversation->reference,
                'type' => $conversation->type,
                'participant_type' => $withCustomer ? 'customer' : $conversation->type,
                'booking_type' => $ride ? 'ride' : ($booking ? 'food' : null),
                'delivery_id' => $ride ? null : $conversation->delivery_reference,
                'trip_id' => $ride ? $conversation->delivery_reference : null,
                'order_id' => $ride ? null : $booking?->legacy_order_id,
                'booking_id' => $ride ? null : $booking?->legacy_booking_id,
                'title' => $withCustomer && $viewer === 'rider' && $customerName !== ''
                    ? $customerName
                    : $conversation->subject,
                'subtitle' => $booking?->summary,
                'subject' => $conversation->subject,
                'rider_id' => $conversation->rider_id,
                'rider_name' => $riders->get($conversation->rider_id),
                'customer_name' => $customerName !== '' ? $customerName : null,
                'last_message' => $last ? $this->message($last) : null,
                'last_message_at' => $this->time($conversation->last_message_at),
                'unread_count' => (int) ($activity->get($conversation->id)?->unread ?? 0),
                'can_message' => $this->canMessage($conversation, $bookings),
                'closed_at' => $this->time($conversation->closed_at),
            ];
        })->values();
    }

    /**
     * The newest messages, oldest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function latestMessages(object $conversation, ?int $afterId = null): Collection
    {
        return DB::table('rider_api_messages')
            ->where('conversation_id', $conversation->id)
            ->when($afterId, fn ($query) => $query->where('id', '>', $afterId))
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->map(fn (object $message) => $this->message($message))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function message(object $message): array
    {
        return [
            'id' => $message->reference,
            'client_message_id' => $message->client_message_id,
            'sender_type' => $message->sender_type,
            'body' => $message->body,
            'status' => $message->status,
            'delivered_at' => $this->time($message->delivered_at),
            'read_at' => $this->time($message->read_at),
            'created_at' => $this->time($message->created_at),
            'attachments' => DB::table('rider_api_message_attachments')
                ->where('message_id', $message->id)
                ->get()
                ->map(fn (object $attachment) => [
                    'id' => $attachment->reference,
                    'original_name' => $attachment->original_name,
                    'mime_type' => $attachment->mime_type,
                    'size_bytes' => $attachment->size_bytes,
                ]),
        ];
    }

    /** With a UTC offset, so a phone in another time zone shows the right time. */
    private function time(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }

    /** @param Collection<string, object> $bookings */
    private function canMessage(object $conversation, Collection $bookings): bool
    {
        if ($conversation->closed_at) {
            return false;
        }
        if (! $conversation->delivery_reference) {
            return $conversation->type === 'support';
        }
        $booking = $bookings->get($conversation->delivery_reference);

        return $booking !== null
            && (int) $booking->rider_id === (int) $conversation->rider_id
            && $booking->active;
    }

    /**
     * The booking behind each conversation, keyed by its reference.
     *
     * @param  Collection<int, object>  $conversations
     * @return Collection<string, object>
     */
    private function bookings(Collection $conversations): Collection
    {
        [$rides, $deliveries] = $conversations->whereNotNull('delivery_reference')
            ->partition(fn (object $conversation) => $conversation->type === self::TYPE_RIDE)
            ->map->pluck('delivery_reference');
        $bookings = collect();

        if ($deliveries->isNotEmpty()) {
            DB::table('rider_api_deliveries')->whereIn('reference', $deliveries->unique()->all())->get()
                ->each(fn (object $delivery) => $bookings->put($delivery->reference, (object) [
                    'rider_id' => $delivery->rider_id,
                    'active' => ! in_array($delivery->current_state, self::FINISHED_DELIVERY_STATES, true),
                    'customer_name' => $delivery->customer_name,
                    'legacy_order_id' => $delivery->legacy_order_id,
                    'legacy_booking_id' => $delivery->legacy_booking_id,
                    'summary' => $delivery->merchant_name ? 'Food order · '.$delivery->merchant_name : 'Food order',
                ]));
        }

        if ($rides->isNotEmpty()) {
            $trips = DB::table('taxi_trips as trip')
                ->join('taxi_quotes as quote', 'quote.id', '=', 'trip.quote_id')
                ->whereIn('trip.id', $rides->unique()->all())
                ->get(['trip.id', 'trip.rider_id', 'trip.customer_id', 'trip.status', 'quote.route']);
            $customers = User::query()->whereKey($trips->pluck('customer_id')->unique()->all())->get()->keyBy('id');
            foreach ($trips as $trip) {
                $route = json_decode($trip->route, true, flags: JSON_THROW_ON_ERROR);
                $bookings->put($trip->id, (object) [
                    'rider_id' => $trip->rider_id,
                    'active' => in_array($trip->status, self::ACTIVE_RIDE_STATUSES, true),
                    'customer_name' => $customers->get($trip->customer_id)?->full_name,
                    'summary' => 'Motor Taxi · '.$route['destination']['label'],
                ]);
            }
        }

        return $bookings;
    }

    /**
     * The last message and the unread count of each conversation. Messages from before
     * the rider deleted the chat stay hidden from the rider.
     *
     * @param  list<int>  $conversationIds
     */
    private function activity(array $conversationIds, string $viewer): Collection
    {
        return DB::table('rider_api_messages as message')
            ->join('rider_api_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->whereIn('conversation.id', $conversationIds)
            ->when($viewer === 'rider', fn ($query) => $query
                ->whereRaw('message.id > COALESCE(conversation.rider_cleared_message_id, 0)'))
            ->groupBy('conversation.id')
            ->selectRaw(
                'conversation.id, MAX(message.id) AS last_id, '
                .'SUM(CASE WHEN message.read_at IS NULL AND message.sender_type <> ? THEN 1 ELSE 0 END) AS unread',
                [$viewer],
            )
            ->get()
            ->keyBy('id');
    }
}
