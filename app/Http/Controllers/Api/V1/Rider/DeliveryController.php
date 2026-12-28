<?php

namespace App\Http\Controllers\Api\V1\Rider;

use App\Http\Controllers\Controller;
use App\Jobs\RedispatchRiderOffers;
use App\LibraryStatus;
use App\Model\Bookings\Bookings;
use App\Model\Bookings\BookingStatus;
use App\Model\Orders\OrderProcess;
use App\Model\Orders\Orders;
use App\Model\Rider\RiderDeclineOrder;
use App\QuickPayCheckout;
use App\Services\AgentCommissionService;
use App\Services\RiderApiService;
use App\Services\RiderBatchingService;
use App\Services\RiderCommissionService;
use App\Services\RiderOfferDispatcher;
use App\Services\UserRewardService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DeliveryController extends Controller
{
    private const TERMINAL_STATES = ['delivered', 'cancelled', 'failed'];

    private const EVENT_TYPES = [
        'accepted',
        'going_to_merchant',
        'arrived_at_merchant',
        'order_not_ready',
        'waiting_started',
        'pickup_verified',
        'picked_up',
        'going_to_customer',
        'arrived_at_customer',
        'customer_unreachable_started',
        'customer_unreachable_resolved',
        'cod_collected',
        'customer_verified',
        'proof_captured',
        'delivered',
        'cancelled',
        'failed',
    ];

    public function __construct(
        private readonly RiderApiService $riders,
        private readonly RiderOfferDispatcher $offerDispatcher,
        private readonly RiderCommissionService $riderCommissions,
        private readonly RiderBatchingService $batching,
    ) {}

    public function currentOffer(Request $request): JsonResponse
    {
        $offer = DB::table('rider_api_offers')
            ->where('rider_id', $this->riders->rider($request)->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('created_at')
            ->first();

        return response()->json([
            'offer' => $offer ? $this->offerData($offer) : null,
        ]);
    }

    public function offers(Request $request): JsonResponse
    {
        $offers = DB::table('rider_api_offers')
            ->where('rider_id', $this->riders->rider($request)->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $offer) => $this->offerData($offer));

        return response()->json(['offers' => $offers]);
    }

    public function offer(Request $request, string $offer): JsonResponse
    {
        return response()->json([
            'offer' => $this->offerData($this->ownedOffer($request, $offer)),
        ]);
    }

    public function acceptOffer(Request $request, string $offer): JsonResponse
    {
        $rider = $this->riders->rider($request);

        $result = DB::transaction(function () use ($rider, $offer) {
            // Serialize accept attempts for this rider, including attempts for
            // different deliveries, so the active-delivery limit is authoritative.
            $this->guardAgainstActiveTaxiTrip((int) $rider->id);

            $record = DB::table('rider_api_offers')
                ->where('rider_id', $rider->id)
                ->where('reference', $offer)
                ->first();
            abort_if(! $record, 404);

            $delivery = DB::table('rider_api_deliveries')->where('id', $record->delivery_id)->lockForUpdate()->first();
            $record = DB::table('rider_api_offers')->where('id', $record->id)->lockForUpdate()->first();

            if ($record->status !== 'pending' || now()->greaterThanOrEqualTo($record->expires_at)) {
                abort(409, 'This delivery offer is no longer available.');
            }
            abort_if(! $delivery || $delivery->current_state !== 'offered', 409, 'This delivery offer is no longer available.');

            $activeDeliveries = DB::table('rider_api_deliveries')
                ->where('rider_id', $rider->id)
                ->whereNotIn('current_state', self::TERMINAL_STATES)
                ->where('id', '!=', $record->delivery_id)
                ->lockForUpdate()
                ->get();
            abort_if(
                $activeDeliveries->count() >= $this->batching->maxActiveDeliveries(),
                409,
                'The maximum number of active deliveries has been reached.',
            );
            abort_if(
                $activeDeliveries->isNotEmpty() && ! $this->batching->addOnPlan($rider->id, $delivery),
                409,
                'This add-on delivery no longer fits the active route.',
            );

            abort_if(
                $delivery->rider_id && (int) $delivery->rider_id !== (int) $rider->id,
                409,
                'This delivery was accepted by another rider.',
            );
            $this->riderCommissions->ensureSufficientWallet($rider->id, $delivery);

            DB::table('rider_api_offers')->where('id', $record->id)->update([
                'status' => 'accepted',
                'responded_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('rider_api_offers')
                ->where('delivery_id', $record->delivery_id)
                ->where('id', '!=', $record->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'expired',
                    'responded_at' => now(),
                    'updated_at' => now(),
                ]);
            $redispatchDeliveryIds = DB::table('rider_api_offers')
                ->where('rider_id', $rider->id)
                ->where('id', '!=', $record->id)
                ->where('status', 'pending')
                ->pluck('delivery_id')
                ->map(fn ($deliveryId) => (int) $deliveryId)
                ->all();
            DB::table('rider_api_offers')
                ->where('rider_id', $rider->id)
                ->where('id', '!=', $record->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'expired',
                    'responded_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('rider_api_delivery_events')->insert([
                'delivery_id' => $record->delivery_id,
                'event_id' => (string) Str::uuid(),
                'type' => 'accepted',
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $delivery->rider_id = $rider->id;
            $this->syncLegacyDelivery($delivery, 'accepted');
            DB::table('rider_api_deliveries')->where('id', $record->delivery_id)->update([
                'rider_id' => $rider->id,
                'current_state' => 'accepted',
                'accepted_at' => now(),
                'updated_at' => now(),
            ]);
            $this->batching->markActiveBatch($rider->id);
            DB::table('rider_api_availability')->updateOrInsert(
                ['rider_id' => $rider->id],
                [
                    'state' => 'active_delivery',
                    'heartbeat_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
            foreach (['merchant', 'customer'] as $type) {
                $exists = DB::table('rider_api_conversations')
                    ->where('rider_id', $rider->id)
                    ->where('type', $type)
                    ->where('delivery_reference', $delivery->reference)
                    ->exists();
                if (! $exists) {
                    DB::table('rider_api_conversations')->insert([
                        'reference' => (string) Str::uuid(),
                        'rider_id' => $rider->id,
                        'type' => $type,
                        'delivery_reference' => $delivery->reference,
                        'subject' => $type === 'merchant'
                            ? $delivery->merchant_name
                            : 'Delivery customer',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return [
                'delivery' => DB::table('rider_api_deliveries')->where('id', $record->delivery_id)->first(),
                'redispatch_delivery_ids' => $redispatchDeliveryIds,
            ];
        });

        if ($result['redispatch_delivery_ids'] !== []) {
            RedispatchRiderOffers::dispatch($result['redispatch_delivery_ids'])->afterCommit();
        }

        return response()->json([
            'message' => 'Delivery offer accepted.',
            'delivery' => $this->deliveryData($result['delivery']),
        ]);
    }

    public function declineOffer(Request $request, string $offer): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $record = $this->ownedOffer($request, $offer);

        if ($record->status !== 'pending') {
            return response()->json(['message' => 'This offer has already been answered.'], 409);
        }

        DB::table('rider_api_offers')->where('id', $record->id)->update([
            'status' => 'declined',
            'decline_reason' => $validated['reason'] ?? null,
            'responded_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Delivery offer declined.']);
    }

    public function active(Request $request): JsonResponse
    {
        $riderId = $this->riders->rider($request)->id;
        $deliveries = DB::table('rider_api_deliveries')
            ->where('rider_id', $riderId)
            ->whereNotIn('current_state', self::TERMINAL_STATES)
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $delivery) => $this->deliveryData($delivery));

        return response()->json([
            // Keep the singular field while older rider app versions migrate.
            'delivery' => $deliveries->first(),
            'deliveries' => $deliveries->values(),
            'route' => $this->batching->routeForRider($riderId),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'completed', 'cancelled', 'failed'])],
            'state' => ['nullable', Rule::in(array_merge(['offered'], self::EVENT_TYPES))],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = DB::table('rider_api_deliveries')
            ->where('rider_id', $this->riders->rider($request)->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (isset($validated['status'])) {
            match ($validated['status']) {
                'active' => $query->whereNotIn('current_state', self::TERMINAL_STATES),
                'completed' => $query->where('current_state', 'delivered'),
                'cancelled' => $query->where('current_state', 'cancelled'),
                'failed' => $query->where('current_state', 'failed'),
            };
        }
        if (isset($validated['state'])) {
            $query->where('current_state', $validated['state']);
        }
        if (isset($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (isset($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }
        if (isset($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($query) use ($search) {
                $query->where('reference', 'like', "%{$search}%")
                    ->orWhere('merchant_name', 'like', "%{$search}%")
                    ->orWhere('pickup_area', 'like', "%{$search}%")
                    ->orWhere('dropoff_area', 'like', "%{$search}%");
            });
        }

        $paginator = $query->cursorPaginate($validated['limit'] ?? 20);

        return response()->json([
            'deliveries' => collect($paginator->items())
                ->map(fn (object $delivery) => $this->deliverySummary($delivery))
                ->values(),
            'next_cursor' => $paginator->nextCursor()?->encode(),
        ]);
    }

    public function show(Request $request, string $delivery): JsonResponse
    {
        $record = $this->ownedDelivery($request, $delivery);

        return response()->json([
            'delivery' => $this->deliveryData($record),
            'timeline' => $this->timeline($record->id),
            'proofs' => $this->proofs($record->id, $record->reference),
        ]);
    }

    public function route(Request $request, string $delivery): JsonResponse
    {
        $record = $this->ownedDelivery($request, $delivery);
        $route = $this->batching->routeForRider((int) $record->rider_id);
        $nextStop = $route['stops'][0] ?? null;

        return response()->json([
            'delivery_id' => $record->reference,
            'leg' => $nextStop ? 'to_'.$nextStop['type'] : null,
            'origin' => $route['origin'],
            'destination' => $nextStop,
            'order_count' => $route['order_count'],
            'is_batched' => $route['is_batched'],
            'distance_meters' => $route['distance_meters'],
            'eta_seconds' => $route['eta_seconds'],
            'stops' => $route['stops'],
        ]);
    }

    public function event(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => ['required', 'uuid'],
            'type' => ['required', Rule::in(self::EVENT_TYPES)],
            'occurred_at' => ['required', 'date'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'metadata' => ['nullable', 'array'],
        ]);

        \Log::info(['occurred_at' => $validated['occurred_at'], 'type' => $validated['type']]);

        return DB::transaction(fn () => $this->recordDeliveryEvent($request, $delivery, $validated), 3);
    }

    private function recordDeliveryEvent(Request $request, string $delivery, array $validated): JsonResponse
    {
        $record = $this->ownedDelivery($request, $delivery);
        $lockedOrder = Orders::query()
            ->whereKey($record->legacy_order_id)
            ->lockForUpdate()
            ->firstOrFail();
        $record = $this->ownedDelivery($request, $delivery, lock: true);

        $existing = DB::table('rider_api_delivery_events')
            ->where('event_id', $validated['event_id'])
            ->lockForUpdate()
            ->first();

        if ($existing) {
            abort_if((int) $existing->delivery_id !== (int) $record->id, 409, 'The event ID belongs to another delivery.');

            return response()->json([
                'message' => 'Delivery event already recorded.',
                'event' => $this->eventData($existing),
                'idempotent_replay' => true,
            ]);
        }

        if ($record->current_state === $validated['type']) {
            $recordedEvent = DB::table('rider_api_delivery_events')
                ->where('delivery_id', $record->id)
                ->where('type', $validated['type'])
                ->latest('id')
                ->first();

            return response()->json([
                'message' => 'Delivery event already recorded.',
                'event' => $recordedEvent ? $this->eventData($recordedEvent) : null,
                'current_state' => $record->current_state,
                'idempotent_replay' => true,
            ]);
        }

        if (! $this->transitionAllowed($record->current_state, $validated['type'])) {
            return response()->json([
                'message' => "The {$validated['type']} event is not allowed after {$record->current_state}.",
                'current_state' => $record->current_state,
                'allowed_events' => $this->allowedEvents($record->current_state),
            ], 409);
        }

        if ($validated['type'] === 'cod_collected' || in_array($validated['type'], self::TERMINAL_STATES, true)) {
            QuickPayCheckout::assertDeliveryUnlocked($record->id);
        }
        if ($validated['type'] === 'cod_collected') {
            abort_if((int) $record->cod_centavos <= 0, 409, 'No cash payment is due for this delivery.');
            abort_if($this->hasCashCollection($record->id), 409, 'Cash has already been collected for this delivery.');
            $validated['metadata']['amount_centavos'] = (int) $record->cod_centavos;
        }

        $occurredAt = $this->riders->databaseDateTime($validated['occurred_at']);
        $payload = $request->all();
        $userId = $request->user()->id;

        $event = DB::transaction(function () use ($record, $validated, $occurredAt, $payload, $userId, $lockedOrder) {
            $eventId = DB::table('rider_api_delivery_events')->insertGetId([
                'delivery_id' => $record->id,
                'event_id' => $validated['event_id'],
                'type' => $validated['type'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'metadata' => isset($validated['metadata'])
                    ? json_encode($validated['metadata'], JSON_THROW_ON_ERROR)
                    : null,
                'occurred_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $updates = [
                'current_state' => $validated['type'],
                'updated_at' => now(),
            ];

            if ($validated['type'] === 'cod_collected') {
                $this->recordCashInLegacyWallet($record->rider_id, (int) $record->cod_centavos);
            }

            if ($validated['type'] === 'arrived_at_customer' && $record->legacy_order_id) {

                DB::table('order')->where('id', $lockedOrder->id)->update([
                    'booking_status_id' => BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER,
                    'order_status_id' => LibraryStatus::STATUS_ARRIVAL_AT_CUSTOMER,
                    'updated_at' => now(),
                ]);

                OrderProcess::query()->firstOrCreate([
                    'status_id' => LibraryStatus::STATUS_ARRIVAL_AT_CUSTOMER,
                    'order_id' => $lockedOrder->id,
                    'user_id' => $userId,
                ]);

                DB::table('rider_api_activity_logs')->insert([
                    'rider_id' => $record->rider_id,
                    'order_id' => $lockedOrder->id,
                    'type' => 'booking_action',
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'recorded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($validated['type'] === 'delivered') {

                $updates['completed_at'] = $occurredAt;

                DB::table('order')->where('id', $lockedOrder->id)->update([
                    'booking_status_id' => BookingStatus::STATUS_BOOKING_DELIVERED,
                    'order_status_id' => LibraryStatus::STATUS_DELIVERED,
                    'updated_at' => now(),
                    'delivered_at' => now(),
                ]);

                OrderProcess::query()->firstOrCreate([
                    'status_id' => LibraryStatus::STATUS_DELIVERED,
                    'order_id' => $lockedOrder->id,
                    'user_id' => $userId,
                ]);

                $this->riderCommissions->deductForCompletedDelivery($record);

                $this->updateAvailabilityAfterTerminal((int) $record->rider_id, (int) $record->id);

            } elseif (in_array($validated['type'], ['cancelled', 'failed'], true)) {
                $updates['completed_at'] = $occurredAt;

                OrderProcess::query()->firstOrCreate([
                    'status_id' => LibraryStatus::STATUS_CANCELLED,
                    'order_id' => $lockedOrder->id,
                    'user_id' => $userId,
                ]);

                $this->updateAvailabilityAfterTerminal((int) $record->rider_id, (int) $record->id);
            }

            DB::table('rider_api_deliveries')->where('id', $record->id)->update($updates);
            if (in_array($validated['type'], self::TERMINAL_STATES, true)) {
                $this->batching->markActiveBatch((int) $record->rider_id);
            }

            $this->syncLegacyDelivery($record, $validated['type']);

            return DB::table('rider_api_delivery_events')->where('id', $eventId)->first();

        });

        return response()->json([
            'message' => 'Delivery event recorded.',
            'event' => $this->eventData($event),
            'current_state' => $validated['type'],
        ], 201);
    }

    public function verifyPickup(Request $request, string $delivery): JsonResponse
    {
        return $this->verifyDeliveryCode($request, $delivery, 'pickup');
    }

    public function verifyCustomer(Request $request, string $delivery): JsonResponse
    {
        return $this->verifyDeliveryCode($request, $delivery, 'customer');
    }

    public function confirmCod(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'amount_centavos' => ['required', 'integer', 'min:1'],
            'collected_at' => ['required', 'date', 'before_or_equal:now'],
        ]);
        $collectedAt = $this->riders->databaseDateTime($validated['collected_at']);

        return DB::transaction(function () use ($request, $delivery, $validated, $collectedAt) {
            $record = $this->ownedDelivery($request, $delivery, lock: true);
            QuickPayCheckout::assertDeliveryUnlocked($record->id);
            $amount = (int) $validated['amount_centavos'];
            if ((int) $record->cod_centavos !== $amount) {
                return response()->json([
                    'message' => 'Collected COD does not match the delivery COD amount.',
                    'expected_centavos' => (int) $record->cod_centavos,
                ], 409);
            }
            abort_unless($this->transitionAllowed($record->current_state, 'cod_collected') && ! $this->hasCashCollection($record->id),
                409, 'COD cannot be confirmed in the current delivery state.');

            $this->recordCashInLegacyWallet($record->rider_id, $amount);
            DB::table('rider_api_deliveries')->where('id', $record->id)->update([
                'current_state' => 'cod_collected',
                'updated_at' => now(),
            ]);
            DB::table('rider_api_delivery_events')->insert([
                'delivery_id' => $record->id,
                'event_id' => (string) Str::uuid(),
                'type' => 'cod_collected',
                'metadata' => json_encode(['amount_centavos' => $amount], JSON_THROW_ON_ERROR),
                'occurred_at' => $collectedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'message' => 'Collected COD confirmed.',
                'amount_centavos' => $amount,
            ]);
        }, 3);
    }

    private function hasCashCollection(int $deliveryId): bool
    {
        return DB::table('rider_api_delivery_events')->where('delivery_id', $deliveryId)
            ->where('type', 'cod_collected')->lockForUpdate()->first(['id']) !== null;
    }

    private function recordCashInLegacyWallet(int $riderId, int $amount): void
    {
        // Current wallets store credit. The delivery event records cash collection.
        if (Schema::hasColumns('rider_api_wallets', ['cash_collected_centavos', 'amount_owed_centavos'])) {
            $wallet = $this->riders->wallet($riderId);
            DB::table('rider_api_wallets')->where('id', $wallet->id)->incrementEach([
                'cash_collected_centavos' => $amount,
                'amount_owed_centavos' => $amount,
            ], ['updated_at' => now()]);
        }
    }

    public function requestProofUpload(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', Rule::in(['photo', 'pin', 'qr', 'signature'])],
        ]);
        $record = $this->ownedDelivery($request, $delivery);
        $plainToken = Str::random(80);
        $reference = (string) Str::uuid();

        DB::table('rider_api_proof_uploads')->insert([
            'reference' => $reference,
            'delivery_id' => $record->id,
            'upload_token_hash' => hash('sha256', $plainToken),
            'method' => $validated['method'],
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'upload_id' => $reference,
            'upload_token' => $plainToken,
            'upload_url' => url("/api/v1/rider/deliveries/{$record->reference}/proof"),
            'expires_at' => now()->addMinutes(10)->toISOString(),
        ], 201);
    }

    public function attachProof(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', Rule::in(['photo', 'pin', 'qr', 'signature'])],
            'upload_id' => ['nullable', 'uuid'],
            'upload_token' => ['nullable', 'string'],
            'file' => ['required_if:method,photo,signature', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'metadata' => ['nullable', 'array'],
        ]);
        $record = $this->ownedDelivery($request, $delivery);

        if (isset($validated['upload_id'])) {
            $upload = DB::table('rider_api_proof_uploads')
                ->where('reference', $validated['upload_id'])
                ->where('delivery_id', $record->id)
                ->first();
            if (
                ! $upload
                || $upload->used_at
                || now()->greaterThan($upload->expires_at)
                || ! isset($validated['upload_token'])
                || ! hash_equals($upload->upload_token_hash, hash('sha256', $validated['upload_token']))
            ) {
                return response()->json(['message' => 'Proof upload authorization is invalid or expired.'], 422);
            }
        }

        $reference = (string) Str::uuid();
        $path = null;
        if ($request->hasFile('file')) {
            $path = $this->storePrivateFile(
                $request->file('file'),
                "rider-delivery-proofs/{$record->reference}",
            );
        }

        try {
            DB::transaction(function () use ($record, $validated, $reference, $path) {
                DB::table('rider_api_delivery_proofs')->insert([
                    'reference' => $reference,
                    'delivery_id' => $record->id,
                    'method' => $validated['method'],
                    'path' => $path,
                    'metadata' => isset($validated['metadata'])
                        ? json_encode($validated['metadata'], JSON_THROW_ON_ERROR)
                        : null,
                    'processing_status' => 'complete',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if (isset($validated['upload_id'])) {
                    DB::table('rider_api_proof_uploads')
                        ->where('reference', $validated['upload_id'])
                        ->update(['used_at' => now(), 'updated_at' => now()]);
                }
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json([
            'message' => 'Proof of delivery attached.',
            'proof' => [
                'id' => $reference,
                'method' => $validated['method'],
                'processing_status' => 'complete',
                'file_url' => $path
                    ? url("/api/v1/rider/deliveries/{$record->reference}/proof/{$reference}/file")
                    : null,
            ],
        ], 201);
    }

    public function proofStatus(Request $request, string $delivery): JsonResponse
    {
        $record = $this->ownedDelivery($request, $delivery);

        return response()->json(['proofs' => $this->proofs($record->id, $record->reference)]);
    }

    public function viewProof(Request $request, string $delivery, string $proof): StreamedResponse
    {
        $record = $this->ownedDelivery($request, $delivery);
        $attachedProof = DB::table('rider_api_delivery_proofs')
            ->where('reference', $proof)
            ->where('delivery_id', $record->id)
            ->first();

        abort_if(! $attachedProof || ! $attachedProof->path, 404);
        abort_unless(Storage::disk('local')->exists($attachedProof->path), 404);

        return Storage::disk('local')->response($attachedProof->path);
    }

    public function issue(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'max:50'],
            'description' => ['required', 'string', 'max:2000'],
        ]);
        $record = $this->ownedDelivery($request, $delivery);
        $reference = (string) Str::uuid();

        DB::table('rider_api_delivery_issues')->insert([
            'reference' => $reference,
            'delivery_id' => $record->id,
            'type' => $validated['type'],
            'description' => $validated['description'],
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => 'Delivery issue reported.',
            'issue' => ['id' => $reference, 'status' => 'open'],
        ], 201);
    }

    public function call(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'party' => ['required', Rule::in(['customer', 'merchant'])],
        ]);
        $record = $this->ownedDelivery($request, $delivery);
        abort_if(in_array($record->current_state, self::TERMINAL_STATES, true), 409, 'Calling is unavailable after delivery completion.');
        $reference = (string) Str::uuid();
        $expiresAt = now()->addMinutes(15);

        DB::table('rider_api_delivery_calls')->insert([
            'reference' => $reference,
            'delivery_id' => $record->id,
            'party' => $validated['party'],
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'call_id' => $reference,
            'relay_number' => config('services.rider_call_relay.number'),
            'expires_at' => $expiresAt->toISOString(),
        ], 201);
    }

    public function shareTrip(Request $request, string $delivery): JsonResponse
    {
        $record = $this->ownedDelivery($request, $delivery);
        abort_if(in_array($record->current_state, self::TERMINAL_STATES, true), 409, 'Trip sharing is unavailable after delivery completion.');
        $plainToken = Str::random(48);
        $reference = (string) Str::uuid();
        $expiresAt = now()->addHours(4);

        DB::table('rider_api_share_links')->insert([
            'reference' => $reference,
            'delivery_id' => $record->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'share_id' => $reference,
            'share_url' => url("/trip/{$plainToken}"),
            'expires_at' => $expiresAt->toISOString(),
        ], 201);
    }

    public function orders(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['new', 'accepted', 'completed', 'cancelled', 'failed', 'active'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $riderId = $this->riders->rider($request)->id;
        $orders = Orders::query()
            ->with(['cart', 'status'])
            ->whereNotNull('store_accepted_at')
            ->whereNotExists(function ($query) use ($riderId) {
                $query->selectRaw('1')
                    ->from('rider_decline_order')
                    ->whereColumn('rider_decline_order.order_id', 'order.id')
                    ->where('rider_decline_order.rider_id', $riderId);
            })
            ->where(function ($query) use ($riderId) {
                $query->where(function ($query) use ($riderId) {
                    $query->whereNull('accepted_at')
                        ->where(function ($query) use ($riderId) {
                            $query->whereNull('rider_id')->orWhere('rider_id', $riderId);
                        })
                        ->whereExists(function ($query) use ($riderId) {
                            $query->selectRaw('1')
                                ->from('rider_api_deliveries')
                                ->join('rider_api_offers', 'rider_api_offers.delivery_id', '=', 'rider_api_deliveries.id')
                                ->whereColumn('rider_api_deliveries.legacy_order_id', 'order.id')
                                ->where('rider_api_offers.rider_id', $riderId)
                                ->where('rider_api_offers.status', 'pending')
                                ->where('rider_api_offers.expires_at', '>', now());
                        });
                })->orWhere(function ($query) use ($riderId) {
                    $query->whereNotNull('accepted_at')
                        ->where(function ($query) use ($riderId) {
                            $query->where('rider_id', $riderId)
                                ->orWhere('accepted_by_rider_id', $riderId);
                        });
                });
            });

        $this->applyLegacyOrderFilters($orders, $validated, $riderId);

        $items = collect($orders->get()
            ->map(fn (Orders $order) => $this->legacyOrderData($order))
            ->all())
            ->sortByDesc('sort_date')
            ->take($validated['limit'] ?? 20)
            ->map(function (array $item) {
                unset($item['sort_date']);

                return $item;
            })
            ->values();

        return response()->json([
            'orders' => $items,
            'next_cursor' => null,
        ]);
    }

    // rider accepts the order, and the order is locked for update to prevent race conditions
    public function acceptBooking(Request $request, Orders $order): JsonResponse
    {
        $riderId = $this->riders->rider($request)->id;

        [$acceptedOrder, $delivery] = DB::transaction(function () use ($riderId, $order) {
            $this->guardAgainstActiveTaxiTrip((int) $riderId);

            $lockedOrder = Orders::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(! $lockedOrder->store_accepted_at, 409, 'This order is not available for riders yet.');
            abort_if($lockedOrder->accepted_by_rider_at, 409, 'This order has already been accepted.');
            abort_if(
                $lockedOrder->rider_id && (int) $lockedOrder->rider_id !== (int) $riderId,
                409,
                'This order is assigned to another rider.',
            );
            abort_if($lockedOrder->booking_status_id === BookingStatus::STATUS_BOOKING_ACCEPTED, 409, 'This order has already been accepted.');
            abort_unless(DB::table('rider_api_deliveries')
                ->join('rider_api_offers', 'rider_api_offers.delivery_id', '=', 'rider_api_deliveries.id')
                ->where('rider_api_deliveries.legacy_order_id', $lockedOrder->id)
                ->where('rider_api_offers.rider_id', $riderId)
                ->where('rider_api_offers.status', 'pending')
                ->where('rider_api_offers.expires_at', '>', now())
                ->exists(), 403, 'This order was not offered to this rider.');

            $lockedOrder->rider_id = $riderId;
            $lockedOrder->accepted_by_rider_id = $riderId;
            $lockedOrder->accepted_by_rider_at = now();
            $lockedOrder->accepted_at = now();
            $lockedOrder->booking_status_id = BookingStatus::STATUS_BOOKING_ACCEPTED;

            $lockedOrder->save();

            $delivery = $this->claimOrderDelivery($lockedOrder, $riderId);
            abort_if(! $delivery, 409, 'The rider delivery could not be prepared.');
            $this->riderCommissions->ensureSufficientWallet($riderId, $delivery);

            DB::table('rider_api_activity_logs')->insert([
                'rider_id' => $riderId,
                'order_id' => $lockedOrder->id,
                'type' => 'booking_accepted',
                'recorded_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$lockedOrder, $delivery];
        });

        return response()->json([
            'message' => 'Order accepted.',
            'order' => [
                'id' => (string) $acceptedOrder->id,
                'rider_id' => (string) $acceptedOrder->rider_id,
                'accepted_by_rider_id' => (string) $acceptedOrder->accepted_by_rider_id,
                'accepted_at' => Carbon::parse($acceptedOrder->accepted_at)->toISOString(),
            ],
            'delivery' => $delivery ? $this->deliveryData($delivery) : null,
        ]);
    }

    public function declineBooking(Request $request, Orders $order): JsonResponse
    {
        $riderId = $this->riders->rider($request)->id;

        abort_if(! $order->store_accepted_at, 409, 'This order is not available for riders yet.');
        abort_if($order->accepted_at, 409, 'An accepted order can no longer be declined.');
        abort_if($order->rider_id && (int) $order->rider_id !== (int) $riderId, 403);

        DB::transaction(function () use ($riderId, $order) {
            $decline = RiderDeclineOrder::query()->firstOrCreate([
                'rider_id' => $riderId,
                'order_id' => $order->id,
            ]);

            if ($decline->wasRecentlyCreated) {
                DB::table('rider_api_activity_logs')->insert([
                    'rider_id' => $riderId,
                    'order_id' => $order->id,
                    'type' => 'booking_declined',
                    'recorded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $deliveryId = DB::table('rider_api_deliveries')
                ->where('legacy_order_id', $order->id)
                ->value('id');

            if ($deliveryId) {
                DB::table('rider_api_offers')
                    ->where('delivery_id', $deliveryId)
                    ->where('rider_id', $riderId)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'declined',
                        'responded_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
        });

        return response()->json([
            'message' => 'Order declined.',
        ]);
    }

    public function acceptAction(Request $request, Orders $order): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in([
                'accept',
                'ready-for-pickup',
                'pickup-order',
                'picked-order',
                'arrival-at-customer',
                'confirm-arrival',
                'delivered-order',
                'cancelled',
                'failed',
            ])],
        ]);

        if ($validated['action'] === 'accept') {
            return $this->acceptBooking($request, $order);
        }

        $riderId = $this->riders->rider($request)->id;
        $payload = $request->all();

        $updatedOrder = DB::transaction(function () use ($request, $validated, $riderId, $order, $payload) {
            $lockedOrder = Orders::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $action = $validated['action'];

            abort_if(
                (int) $lockedOrder->rider_id !== (int) $riderId
                && (int) $lockedOrder->accepted_by_rider_id !== (int) $riderId,
                403,
                'This order is assigned to another rider.',
            );

            $transition = match ($action) {
                'ready-for-pickup' => [
                    'from' => [
                        BookingStatus::STATUS_BOOKING_ACCEPTED,
                        BookingStatus::STATUS_BOOKING_PROCESSING,
                        BookingStatus::STATUS_BOOKING_READY_FOR_PICKUP,
                    ],
                    'booking_status' => BookingStatus::STATUS_BOOKING_READY_FOR_PICKUP,
                    'order_status' => LibraryStatus::STATUS_READY_FOR_PICKUP,
                    'delivery_state' => 'arrived_at_merchant',
                ],
                'pickup-order', 'picked-order', 'accepted' => [
                    'from' => [BookingStatus::STATUS_BOOKING_READY_FOR_PICKUP, BookingStatus::STATUS_BOOKING_ACCEPTED, BookingStatus::STATUS_BOOKING_PROCESSING],
                    'booking_status' => BookingStatus::STATUS_BOOKING_RIDER_PICKED_UP,
                    'order_status' => LibraryStatus::STATUS_RIDER_ON_THE_WAY_TO_CUSTOMER,
                    'delivery_state' => 'picked_up',
                ],
                'arrival-at-customer', 'confirm-arrival' => [
                    'from' => [
                        BookingStatus::STATUS_BOOKING_RIDER_PICKED_UP,
                        BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER,
                    ],
                    'booking_status' => BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER,
                    'order_status' => LibraryStatus::STATUS_ARRIVAL_AT_CUSTOMER,
                    'delivery_state' => 'arrived_at_customer',
                ],
                'delivered-order' => [
                    'from' => [BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER],
                    'booking_status' => BookingStatus::STATUS_BOOKING_DELIVERED,
                    'order_status' => LibraryStatus::STATUS_DELIVERED,
                    'delivery_state' => 'delivered',
                ],
                'cancelled' => [
                    'from' => range(BookingStatus::STATUS_BOOKING_ACCEPTED, BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER),
                    'booking_status' => BookingStatus::STATUS_BOOKING_CANCELLED,
                    'order_status' => LibraryStatus::STATUS_CANCELLED,
                    'delivery_state' => 'cancelled',
                ],
                'failed' => [
                    'from' => range(BookingStatus::STATUS_BOOKING_ACCEPTED, BookingStatus::STATUS_BOOKING_ARRIVAL_AT_CUSTOMER),
                    'booking_status' => BookingStatus::STATUS_BOOKING_CANCELLED,
                    'order_status' => LibraryStatus::STATUS_CANCELLED,
                    'delivery_state' => 'failed',
                ],
            };

            abort_if(
                ! in_array((int) $lockedOrder->booking_status_id, $transition['from'], true),
                409,
                'This action is not allowed for the current order status.',
            );

            if (in_array($transition['delivery_state'], self::TERMINAL_STATES, true)) {
                QuickPayCheckout::assertOrderDeliveryUnlocked($lockedOrder->id);
            }

            if ($action === 'delivered-order') {
                $deliveryState = DB::table('rider_api_deliveries')
                    ->where('legacy_order_id', $lockedOrder->id)
                    ->value('current_state');

                abort_if(
                    $deliveryState !== 'proof_captured',
                    409,
                    'Delivery proof is required before completing the order.',
                );
            }

            $lockedOrder->booking_status_id = $transition['booking_status'];
            $lockedOrder->order_status_id = $transition['order_status'];

            if ($action === 'delivered-order') {
                $lockedOrder->delivered_at = now();
            }

            $lockedOrder->save();

            OrderProcess::query()->firstOrCreate([
                'status_id' => $lockedOrder->order_status_id,
                'order_id' => $lockedOrder->id,
                'user_id' => $request->user()->id,
            ]);

            $delivery = $this->syncOrderDeliveryState(
                $lockedOrder,
                $riderId,
                $transition['delivery_state'],
            );

            if ($action === 'delivered-order' && $delivery) {
                $this->riderCommissions->deductForCompletedDelivery($delivery);
            }

            DB::table('rider_api_activity_logs')->insert([
                'rider_id' => $riderId,
                'order_id' => $lockedOrder->id,
                'type' => 'booking_action',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'recorded_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$lockedOrder->fresh(), $delivery];
        });

        [$updatedOrder, $delivery] = $updatedOrder;

        return response()->json([
            'message' => 'Order action completed.',
            'order' => [
                'id' => (string) $updatedOrder->id,
                'status_id' => (int) $updatedOrder->order_status_id,
                'rider_id' => (string) $updatedOrder->rider_id,
                'accepted_by_rider_id' => (string) $updatedOrder->accepted_by_rider_id,
                'accepted_at' => $updatedOrder->accepted_at
                    ? Carbon::parse($updatedOrder->accepted_at)->toISOString()
                    : null,
                'delivered_at' => $updatedOrder->delivered_at,
            ],
            'delivery' => $delivery ? $this->deliveryData($delivery) : null,
        ]);
    }

    private function guardAgainstActiveTaxiTrip(int $riderId): void
    {
        DB::table('rider')->where('id', $riderId)->lockForUpdate()->first();

        if (config('taxi.enabled') && in_array($riderId, config('taxi.pilot_rider_ids', []), true)) {
            abort_if(DB::table('taxi_trips')->where('active_rider_id', $riderId)
                ->lockForUpdate()->first(['id']), 409, 'Finish your active taxi trip first.');
        }
    }

    private function claimOrderDelivery(Orders $order, int $riderId): ?object
    {
        $reference = $this->offerDispatcher->dispatchOrder($order);

        if (! $reference) {
            return null;
        }

        $delivery = DB::table('rider_api_deliveries')
            ->where('legacy_order_id', $order->getKey())
            ->lockForUpdate()
            ->first();

        abort_if(! $delivery, 409, 'The rider delivery could not be prepared.');
        abort_if(
            $delivery->rider_id && (int) $delivery->rider_id !== $riderId,
            409,
            'This order is assigned to another rider.',
        );

        $activeDeliveries = DB::table('rider_api_deliveries')
            ->where('rider_id', $riderId)
            ->where('id', '!=', $delivery->id)
            ->whereNotIn('current_state', self::TERMINAL_STATES)
            ->lockForUpdate()
            ->get();
        abort_if(
            $activeDeliveries->count() >= $this->batching->maxActiveDeliveries(),
            409,
            'The maximum number of active deliveries has been reached.',
        );
        abort_if(
            $activeDeliveries->isNotEmpty() && ! $this->batching->addOnPlan($riderId, $delivery),
            409,
            'This add-on delivery no longer fits the active route.',
        );

        DB::table('rider_api_deliveries')->where('id', $delivery->id)->update([
            'rider_id' => $riderId,
            'current_state' => 'accepted',
            'accepted_at' => now(),
            'updated_at' => now(),
        ]);
        $this->batching->markActiveBatch($riderId);

        DB::table('rider_api_offers')
            ->where('delivery_id', $delivery->id)
            ->where('rider_id', $riderId)
            ->where('status', 'pending')
            ->update([
                'status' => 'accepted',
                'responded_at' => now(),
                'updated_at' => now(),
            ]);
        DB::table('rider_api_offers')
            ->where('rider_id', $riderId)
            ->where('delivery_id', '!=', $delivery->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'expired',
                'responded_at' => now(),
                'updated_at' => now(),
            ]);
        DB::table('rider_api_offers')
            ->where('delivery_id', $delivery->id)
            ->where('rider_id', '!=', $riderId)
            ->where('status', 'pending')
            ->update([
                'status' => 'expired',
                'responded_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('rider_api_delivery_events')->insert([
            'delivery_id' => $delivery->id,
            'event_id' => (string) Str::uuid(),
            'type' => 'accepted',
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (['merchant', 'customer'] as $type) {
            $exists = DB::table('rider_api_conversations')
                ->where('rider_id', $riderId)
                ->where('type', $type)
                ->where('delivery_reference', $delivery->reference)
                ->exists();

            if (! $exists) {
                DB::table('rider_api_conversations')->insert([
                    'reference' => (string) Str::uuid(),
                    'rider_id' => $riderId,
                    'type' => $type,
                    'delivery_reference' => $delivery->reference,
                    'subject' => $type === 'merchant'
                        ? $delivery->merchant_name
                        : 'Delivery customer',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
        DB::table('rider_api_availability')->updateOrInsert(
            ['rider_id' => $riderId],
            [
                'state' => 'active_delivery',
                'heartbeat_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        return DB::table('rider_api_deliveries')->where('id', $delivery->id)->first();
    }

    private function syncOrderDeliveryState(Orders $order, int $riderId, string $state): ?object
    {
        $delivery = DB::table('rider_api_deliveries')
            ->where('legacy_order_id', $order->getKey())
            ->lockForUpdate()
            ->first();

        if (! $delivery) {
            $delivery = $this->claimOrderDelivery($order, $riderId);
        }

        if (! $delivery) {
            return null;
        }

        abort_if((int) $delivery->rider_id !== $riderId, 403, 'This delivery is assigned to another rider.');

        $updates = [
            'current_state' => $state,
            'updated_at' => now(),
        ];

        if (in_array($state, self::TERMINAL_STATES, true)) {
            $updates['completed_at'] = now();
            $this->updateAvailabilityAfterTerminal($riderId, (int) $delivery->id);
        }

        DB::table('rider_api_deliveries')->where('id', $delivery->id)->update($updates);
        if (in_array($state, self::TERMINAL_STATES, true)) {
            $this->batching->markActiveBatch($riderId);
        }
        DB::table('rider_api_delivery_events')->insert([
            'delivery_id' => $delivery->id,
            'event_id' => (string) Str::uuid(),
            'type' => $state,
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('rider_api_deliveries')->where('id', $delivery->id)->first();
    }

    private function applyLegacyOrderFilters($orders, array $validated, int $riderId): void
    {
        match ($validated['status'] ?? null) {
            'new' => [
                $orders->whereNull('accepted_at')
                    ->whereNotIn('status_id', [7, 8])
                    ->whereNotExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, self::TERMINAL_STATES)),
            ],
            'accepted' => [
                $orders->whereNotNull('accepted_at')
                    ->whereNotIn('status_id', [7, 8])
                    ->whereNotExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, self::TERMINAL_STATES)),
            ],
            'active' => [
                $orders->whereNotIn('status_id', [7, 8])
                    ->whereNotExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, self::TERMINAL_STATES)),
            ],
            'completed' => [
                $orders->where(fn ($query) => $query->where('status_id', 7)
                    ->orWhereExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, ['delivered']))),
            ],
            'cancelled' => [
                $orders->where(fn ($query) => $query->where('status_id', 8)
                    ->orWhereExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, ['cancelled']))),
            ],
            'failed' => [
                $orders->whereExists(fn ($query) => $this->linkedDeliveryInStates($query, 'legacy_order_id', 'order', $riderId, ['failed'])),
            ],
            default => null,
        };

        if (isset($validated['date_from'])) {
            $orders->whereDate('submitted_at', '>=', $validated['date_from']);
        }
        if (isset($validated['date_to'])) {
            $orders->whereDate('submitted_at', '<=', $validated['date_to']);
        }
        if (isset($validated['search'])) {
            $search = $validated['search'];
            $orders->whereHas('cart', fn ($query) => $query->where('order_no', 'like', "%{$search}%"));
        }
    }

    // This function is used to filter orders based on their linked delivery states.
    // It adds a subquery to the main query to check if there are any linked deliveries for the given rider that are in the specified states.
    // If such deliveries exist, the main query will be filtered accordingly.
    private function linkedDeliveryInStates($query, string $legacyColumn, string $legacyTable, int $riderId, array $states): void
    {
        $query->selectRaw('1')
            ->from('rider_api_deliveries')
            ->whereColumn("rider_api_deliveries.{$legacyColumn}", "{$legacyTable}.id")
            ->where('rider_api_deliveries.rider_id', $riderId)
            ->whereIn('rider_api_deliveries.current_state', $states);
    }

    private function legacyOrderData(Orders $order): array
    {
        $cart = $order->cart;

        if ($cart) {
            $cart->loadMissing(['address', 'payment', 'partnerlocation', 'details.item']);
        }

        return [
            ...$order->toArray(),
            'type' => 'order',
            'option' => 1,
            'job_order_format' => 'JO '.($cart?->order_no ?? $order->id),
            'summary' => $cart?->cartItemSummary(),
            'cart_total' => $cart?->cartItemTotal(),
            'logs' => $order->getActionLogs(),
            'action' => $order->getRiderAction(),
            'submitted_at_' => $order->submitted_at
                ? date('d-m-Y G:ia', strtotime($order->submitted_at))
                : null,
            'formated_submitted_at_' => $order->submitted_at
                ? date('D, d M h:ia', strtotime($order->submitted_at))
                : null,
            'sort_date' => $order->submitted_at ?? $order->created_at,
        ];
    }

    private function legacyBookingData(Bookings $booking): array
    {
        return [
            ...$booking->toArray(),
            'type' => 'booking',
            'option' => 2,
            'job_order_format' => 'JO '.$booking->job_order,
            'created_at_format' => $booking->created_at
                ? date('D, d M h:ia', strtotime($booking->created_at))
                : null,
            'booking_date_and_time_format' => date('F d, Y', strtotime($booking->booking_date)).' @ '.date('h:ia', strtotime($booking->booking_time)),
            'delivery_rate_format' => number_format($booking->delivery_rate, 2),
            'logs' => $booking->getActionLogs(),
            'action' => $booking->getRiderAction(),
            'sort_date' => $booking->created_at,
        ];
    }

    public function order(Request $request, string $order): JsonResponse
    {
        return $this->show($request, $order);
    }

    private function verifyDeliveryCode(Request $request, string $delivery, string $type): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);
        $record = $this->ownedDelivery($request, $delivery);
        $column = $type === 'pickup' ? 'pickup_code_hash' : 'customer_code_hash';
        $event = $type === 'pickup' ? 'pickup_verified' : 'customer_verified';

        if (! $record->{$column}) {
            return response()->json(['message' => ucfirst($type).' verification is not configured for this delivery.'], 409);
        }
        if (! hash_equals($record->{$column}, hash('sha256', $validated['code']))) {
            return response()->json(['message' => 'The verification code is incorrect.'], 422);
        }
        if (! $this->transitionAllowed($record->current_state, $event)) {
            return response()->json(['message' => ucfirst($type).' verification is not allowed in the current state.'], 409);
        }

        DB::transaction(function () use ($record, $event) {
            DB::table('rider_api_deliveries')->where('id', $record->id)->update([
                'current_state' => $event,
                'updated_at' => now(),
            ]);
            DB::table('rider_api_delivery_events')->insert([
                'delivery_id' => $record->id,
                'event_id' => (string) Str::uuid(),
                'type' => $event,
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => ucfirst($type).' verification confirmed.']);
    }

    private function ownedOffer(Request $request, string $reference): object
    {
        $offer = DB::table('rider_api_offers')
            ->where('rider_id', $this->riders->rider($request)->id)
            ->where('reference', $reference)
            ->first();
        abort_if(! $offer, 404);

        return $offer;
    }

    private function ownedDelivery(Request $request, string $identifier, bool $lock = false): object
    {

        $riderId = $this->riders->rider($request)->id;

        $query = DB::table('rider_api_deliveries')
            ->where('rider_id', (int) $riderId)
            ->when($lock, fn ($query) => $query->lockForUpdate());

        $delivery = ctype_digit((string) $identifier)
            ? $query->where('legacy_order_id', (int) $identifier)->first()
            : $query->where('reference', $identifier)->first();
        abort_if(! $delivery, 404);

        return $delivery;
    }

    /**
     * @return array<string, mixed>
     */
    private function offerData(object $offer): array
    {
        $delivery = DB::table('rider_api_deliveries')->where('id', $offer->delivery_id)->first();
        $routeImpact = $this->batching->addOnPlan((int) $offer->rider_id, $delivery);
        $isAddOn = $this->batching->activeCount((int) $offer->rider_id, (int) $delivery->id) > 0;
        if ($routeImpact) {
            // Do not expose exact customer coordinates or addresses before acceptance.
            unset($routeImpact['stops']);
        }

        return [
            'id' => $offer->reference,
            'status' => $offer->status,
            'merchant_name' => $delivery->merchant_name,
            'pickup_area' => $delivery->pickup_area,
            'dropoff_area' => $delivery->dropoff_area,
            'distance_meters' => $delivery->distance_meters,
            'eta_seconds' => $delivery->eta_seconds,
            'earnings_centavos' => (int) $delivery->earnings_centavos,
            'commission_percentage' => (float) $delivery->commission_percentage,
            'commission_centavos' => $this->riderCommissions->commissionCentavos($delivery),
            'cod_centavos' => (int) $delivery->cod_centavos,
            'order_count' => (int) $delivery->order_count,
            'is_batched' => (bool) $delivery->is_batched,
            'offer_type' => $isAddOn ? 'add_on' : 'standard',
            'route_compatible' => ! $isAddOn || $routeImpact !== null,
            'route_impact' => $routeImpact,
            'expires_at' => $offer->expires_at,
            'server_time' => now()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryData(object $delivery): array
    {
        return [
            ...$this->deliverySummary($delivery),
            'pickup' => [
                'area' => $delivery->pickup_area,
                'address' => $delivery->pickup_address,
                'latitude' => $delivery->pickup_latitude,
                'longitude' => $delivery->pickup_longitude,
            ],
            'dropoff' => [
                'area' => $delivery->dropoff_area,
                'address' => $delivery->dropoff_address,
                'latitude' => $delivery->dropoff_latitude,
                'longitude' => $delivery->dropoff_longitude,
            ],
            'customer' => [
                'name' => $delivery->customer_name,
                'mobile' => $this->riders->maskPhone($delivery->customer_mobile),
            ],
            'route_url' => url("/api/v1/rider/deliveries/{$delivery->reference}/route"),
            'legacy_order_id' => $delivery->legacy_order_id,
            'legacy_booking_id' => $delivery->legacy_booking_id,
            'payment_method' => $this->deliveryPaymentMethod($delivery),
        ];
    }

    private function deliveryPaymentMethod(object $delivery): ?string
    {
        if (
            ! $delivery->legacy_order_id
            || ! Schema::hasTable('order')
            || ! Schema::hasTable('cart')
            || ! Schema::hasColumn('cart', 'payment_id')
            || ! Schema::hasTable('payment_method')
        ) {
            return null;
        }

        $title = DB::table('order')
            ->join('cart', 'cart.id', '=', 'order.cart_id')
            ->join('payment_method', 'payment_method.id', '=', 'cart.payment_id')
            ->where('order.id', $delivery->legacy_order_id)
            ->value('payment_method.title');

        return $title === null ? null : (string) $title;
    }

    /**
     * @return array<string, mixed>
     */
    private function deliverySummary(object $delivery): array
    {
        return [
            'id' => $delivery->reference,
            'state' => $delivery->current_state,
            'merchant_name' => $delivery->merchant_name,
            'pickup_area' => $delivery->pickup_area,
            'dropoff_area' => $delivery->dropoff_area,
            'earnings_centavos' => (int) $delivery->earnings_centavos,
            'commission_percentage' => (float) $delivery->commission_percentage,
            'commission_centavos' => $this->riderCommissions->commissionCentavos($delivery),
            'cod_centavos' => (int) $delivery->cod_centavos,
            'order_count' => (int) $delivery->order_count,
            'is_batched' => (bool) $delivery->is_batched,
            'accepted_at' => $delivery->accepted_at,
            'completed_at' => $delivery->completed_at,
            'created_at' => $delivery->created_at,
        ];
    }

    private function transitionAllowed(string $currentState, string $event): bool
    {
        \Log::info(['currentState' => $currentState, 'event' => $event, 'allowedEvents' => $this->allowedEvents($currentState)]);

        return in_array($event, $this->allowedEvents($currentState), true);
    }

    /**
     * @return list<string>
     */
    private function allowedEvents(string $state): array
    {
        $normal = match ($state) {
            'offered' => ['accepted'],
            'accepted' => ['going_to_merchant'],
            'going_to_merchant' => ['arrived_at_merchant'],
            'arrived_at_merchant' => ['order_not_ready', 'waiting_started', 'pickup_verified'],
            'order_not_ready' => ['waiting_started', 'pickup_verified'],
            'waiting_started' => ['pickup_verified'],
            'pickup_verified' => ['picked_up'],
            'picked_up' => ['going_to_customer'],
            'going_to_customer' => ['arrived_at_customer'],
            'arrived_at_customer' => [
                'customer_unreachable_started',
                'cod_collected',
                'customer_verified',
                'proof_captured',
            ], // if mag error specially naa na ka didto sa cod_collected, dapat mabalik sya arrived_at_customer
            'customer_unreachable_started' => ['customer_unreachable_resolved'],
            'customer_unreachable_resolved' => ['cod_collected', 'customer_verified'],
            'cod_collected' => ['customer_verified', 'proof_captured'],
            'customer_verified' => ['proof_captured'],
            'proof_captured' => ['delivered'],
            default => [],
        };

        // unsa ba dapat ang current state if COD_COLLECTED, CUSTOMER_VERIFIED, PROOF_CAPTURED, DELIVERED, CANCELLED, FAILED

        return in_array($state, self::TERMINAL_STATES, true)
            ? []
            : [...$normal, 'cancelled', 'failed'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function timeline(int $deliveryId): array
    {
        return DB::table('rider_api_delivery_events')
            ->where('delivery_id', $deliveryId)
            ->orderBy('occurred_at')
            ->get()
            ->map(fn (object $event) => $this->eventData($event))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function eventData(object $event): array
    {
        return [
            'event_id' => $event->event_id,
            'type' => $event->type,
            'occurred_at' => $event->occurred_at,
            'metadata' => $event->metadata
                ? json_decode($event->metadata, true, 512, JSON_THROW_ON_ERROR)
                : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function proofs(int $deliveryId, ?string $deliveryReference = null): array
    {
        return DB::table('rider_api_delivery_proofs')
            ->where('delivery_id', $deliveryId)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (object $proof) => [
                'id' => $proof->reference,
                'method' => $proof->method,
                'processing_status' => $proof->processing_status,
                'created_at' => $proof->created_at,
                'file_url' => $proof->path && $deliveryReference
                    ? url("/api/v1/rider/deliveries/{$deliveryReference}/proof/{$proof->reference}/file")
                    : null,
            ])
            ->all();
    }

    private function updateAvailabilityAfterTerminal(int $riderId, int $terminalDeliveryId): void
    {
        $hasAnotherActiveDelivery = DB::table('rider_api_deliveries')
            ->where('rider_id', $riderId)
            ->where('id', '!=', $terminalDeliveryId)
            ->whereNotIn('current_state', self::TERMINAL_STATES)
            ->exists();

        DB::table('rider_api_availability')
            ->where('rider_id', $riderId)
            ->update([
                'state' => $hasAnotherActiveDelivery ? 'active_delivery' : 'available',
                'updated_at' => now(),
            ]);
    }

    private function storePrivateFile(UploadedFile $file, string $directory): string
    {
        $path = $file->store($directory, 'local');

        if (! $path) {
            throw new RuntimeException('The private delivery file could not be stored.');
        }

        return $path;
    }

    private function syncLegacyDelivery(object $delivery, string $event): void
    {
        if ($delivery->legacy_order_id && Schema::hasTable('order')) {
            $updates = match ($event) {
                'accepted' => [
                    'accepted_by_rider_id' => $delivery->rider_id,
                    'accepted_at' => now(),
                ],
                'picked_up' => ['status_id' => 5],
                'delivered' => ['status_id' => 7, 'delivered_at' => now()],
                'cancelled', 'failed' => ['status_id' => 7],
                default => [],
            };

            if (Schema::hasColumn('order', 'order_status_id')) {
                if ($event === 'delivered') {
                    $updates['order_status_id'] = LibraryStatus::STATUS_DELIVERED;
                } elseif (in_array($event, ['cancelled', 'failed'], true)) {
                    $updates['order_status_id'] = LibraryStatus::STATUS_CANCELLED;
                }
            }

            if ($updates !== []) {
                DB::table('order')->where('id', $delivery->legacy_order_id)->update($updates);

                if ($order = Orders::query()->find($delivery->legacy_order_id)) {
                    app(AgentCommissionService::class)->sync($order);
                    app(UserRewardService::class)->sync($order);
                }
            }
        }

        if ($delivery->legacy_booking_id && Schema::hasTable('bookings')) {
            $updates = match ($event) {
                'accepted' => [
                    'accepted_by_rider_id' => $delivery->rider_id,
                    'accepted_at' => now(),
                ],
                'picked_up' => ['status_id' => 4],
                'delivered' => ['status_id' => 6],
                default => [],
            };
            if ($updates !== []) {
                DB::table('bookings')->where('id', $delivery->legacy_booking_id)->update($updates);
            }
        }

    }
}
