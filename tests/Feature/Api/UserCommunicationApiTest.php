<?php

namespace Tests\Feature\Api;

use App\Jobs\SendConversationMessagePush;
use App\Model\Rider\Rider;
use App\Services\FirebasePush;
use App\Services\RiderApiService;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserCommunicationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_use_their_delivery_conversation(): void
    {
        Storage::fake('local');
        $user = $this->createUser('customer@example.com');
        $conversationReference = $this->createCustomerConversation($user);

        $this->apiAs($user)
            ->getJson('/api/v1/user/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $conversationReference);

        $attachmentId = $this->apiAs($user)
            ->post("/api/v1/user/conversations/{$conversationReference}/attachments", [
                'file' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated()
            ->json('attachment.id');

        $clientMessageId = (string) Str::uuid();
        $this->apiAs($user)
            ->postJson("/api/v1/user/conversations/{$conversationReference}/messages", [
                'client_message_id' => $clientMessageId,
                'body' => 'I am waiting at the drop-off point.',
                'attachment_ids' => [$attachmentId],
            ])
            ->assertCreated()
            ->assertJsonPath('message.sender_type', 'customer')
            ->assertJsonPath('message.attachments.0.id', $attachmentId);

        $this->apiAs($user)
            ->postJson("/api/v1/user/conversations/{$conversationReference}/read")
            ->assertOk();

        $this->assertDatabaseHas('rider_api_messages', [
            'client_message_id' => $clientMessageId,
            'sender_type' => 'customer',
        ]);
        $this->assertDatabaseHas('rider_api_messages', [
            'sender_type' => 'rider',
            'status' => 'read',
        ]);
    }

    public function test_customer_cannot_access_another_customers_conversation(): void
    {
        $owner = $this->createUser('owner@example.com');
        $otherCustomer = $this->createUser('other@example.com');
        $conversationReference = $this->createCustomerConversation($owner);

        $this->apiAs($otherCustomer)
            ->getJson("/api/v1/user/conversations/{$conversationReference}")
            ->assertNotFound();

        $this->apiAs($otherCustomer)
            ->postJson("/api/v1/user/conversations/{$conversationReference}/messages", [
                'client_message_id' => (string) Str::uuid(),
                'body' => 'Unauthorized message.',
            ])
            ->assertNotFound();
    }

    public function test_food_customer_and_rider_message_each_other(): void
    {
        Queue::fake([SendConversationMessagePush::class]);
        $customer = $this->createUser('customer@example.com');
        $riderUser = $this->createUser('rider@example.com');
        $chat = $this->createCustomerConversation($customer);
        $rider = Rider::query()->firstOrFail();
        $this->partialMock(RiderApiService::class, function ($mock) use ($rider) {
            $mock->shouldReceive('riderForUser')->andReturn($rider);
            $mock->shouldReceive('rider')->andReturn($rider);
            $mock->shouldReceive('accountStatus')->andReturn(['allowed' => true]);
        });
        DB::table('rider_api_deliveries')->update(['customer_name' => 'Lara Cruz', 'merchant_name' => 'Lola Cafe']);
        $orderId = DB::table('order')->value('id');

        $this->apiAs($customer)->getJson('/api/v1/user/conversations')->assertOk()
            ->assertJsonPath('conversations.0.order_id', $orderId)
            ->assertJsonPath('conversations.0.booking_type', 'food')
            ->assertJsonPath('conversations.0.rider_name', 'Test Rider')
            ->assertJsonPath('conversations.0.unread_count', 1)
            ->assertJsonPath('conversations.0.last_message.body', 'I am on my way.');
        $this->apiAs($customer)->postJson("/api/v1/user/conversations/$chat/messages", [
            'client_message_id' => (string) Str::uuid(), 'body' => 'Leave it at the desk.',
        ])->assertCreated();

        $this->riderAs($riderUser)->getJson('/api/v1/rider/conversations')->assertOk()
            ->assertJsonPath('conversations.0.title', 'Lara Cruz')
            ->assertJsonPath('conversations.0.subtitle', 'Food order · Lola Cafe')
            ->assertJsonPath('conversations.0.unread_count', 1)
            ->assertJsonPath('conversations.0.last_message.body', 'Leave it at the desk.');
        $this->riderAs($riderUser)->postJson("/api/v1/rider/conversations/$chat/messages", [
            'client_message_id' => (string) Str::uuid(), 'body' => 'Okay, thank you.',
        ])->assertCreated();
        $this->apiAs($customer)->getJson("/api/v1/user/conversations/$chat")->assertOk()
            ->assertJsonPath('messages.*.body', ['I am on my way.', 'Leave it at the desk.', 'Okay, thank you.']);

        DB::table('rider_api_devices')->insert([
            'reference' => (string) Str::uuid(), 'rider_id' => $rider->id, 'device_key' => 'phone', 'platform' => 'android',
            'push_token' => Crypt::encryptString('rider-token'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $firebase = \Mockery::mock(FirebasePush::class);
        $firebase->shouldReceive('send')->once()->withArgs(fn ($token, $title, $body, $data) => $token === 'rider-token'
            && $body === 'Leave it at the desk.' && $data['conversation_id'] === $chat && $data['booking_type'] === 'food')
            ->andReturn('sent');
        Queue::pushed(SendConversationMessagePush::class)->first()->handle($firebase);

        DB::table('rider_api_deliveries')->update(['current_state' => 'delivered']);
        $this->apiAs($customer)->postJson("/api/v1/user/conversations/$chat/messages", [
            'client_message_id' => (string) Str::uuid(), 'body' => 'Too late.',
        ])->assertForbidden();
    }

    public function test_long_conversations_keep_showing_the_newest_messages(): void
    {
        $user = $this->createUser('customer@example.com');
        $chat = $this->createCustomerConversation($user);
        $conversationId = DB::table('rider_api_conversations')->value('id');
        foreach (range(1, 60) as $number) {
            DB::table('rider_api_messages')->insert([
                'reference' => (string) Str::uuid(), 'conversation_id' => $conversationId,
                'client_message_id' => (string) Str::uuid(), 'sender_type' => 'rider',
                'body' => "Message $number", 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->apiAs($user)->getJson("/api/v1/user/conversations/$chat")->assertOk()
            ->assertJsonCount(50, 'messages')
            ->assertJsonPath('messages.0.body', 'Message 11')
            ->assertJsonPath('messages.49.body', 'Message 60');
    }

    private function riderAs(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum')->withHeader('X-Admin-Request', 'apiRequestHandle001');
    }

    private function createUser(string $email): User
    {
        return User::query()->forceCreate([
            'name' => 'Test Customer',
            'email' => $email,
            'password' => bcrypt('password'),
        ]);
    }

    private function createCustomerConversation(User $user): string
    {
        if (! Schema::hasTable('order')) {
            Schema::create('order', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
            });
        }
        if (! Schema::hasTable('bookings')) {
            Schema::create('bookings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
            });
        }

        $orderId = DB::table('order')->insertGetId(['user_id' => $user->id]);
        $riderId = DB::table('rider')->insertGetId([
            'name' => 'Test Rider',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryReference = (string) Str::uuid();
        DB::table('rider_api_deliveries')->insert([
            'reference' => $deliveryReference,
            'rider_id' => $riderId,
            'legacy_order_id' => $orderId,
            'current_state' => 'accepted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversationReference = (string) Str::uuid();
        $conversationId = DB::table('rider_api_conversations')->insertGetId([
            'reference' => $conversationReference,
            'rider_id' => $riderId,
            'type' => 'customer',
            'delivery_reference' => $deliveryReference,
            'subject' => 'Delivery customer',
            'last_message_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('rider_api_messages')->insert([
            'reference' => (string) Str::uuid(),
            'conversation_id' => $conversationId,
            'client_message_id' => (string) Str::uuid(),
            'sender_type' => 'rider',
            'body' => 'I am on my way.',
            'status' => 'sent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $conversationReference;
    }

    private function apiAs(User $user): static
    {
        return $this->actingAs($user, 'api')
            ->withHeader('X-Admin-Request', 'apiRequestHandle001');
    }
}
