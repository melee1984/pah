<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnsureMerchantBranch;
use App\LibraryStatus;
use App\MerchantBranchUser;
use App\Model\Cart;
use App\Services\MerchantOrderReceipt;
use App\Services\RiderOfferDispatcher;
use App\StatementAccount;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MerchantLoginBranchTest extends TestCase
{
    use RefreshDatabase;

    private User $parentUser;

    private User $merchantUser;

    private int $partnerId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('users', function (Blueprint $table) {
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->string('mobile')->nullable();
            $table->string('api_token', 100)->nullable();
        });

        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('restaurant_name');
            $table->timestamps();
        });

        Schema::create('partner_location', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->string('address_1');
            $table->string('address_2')->nullable();
            $table->string('city')->nullable();
            $table->string('mobile')->nullable();
            $table->string('telephone')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        $parentUserId = DB::table('users')->insertGetId([
            'name' => 'Merchant Owner',
            'firstname' => 'Merchant',
            'lastname' => 'Owner',
            'email' => 'parent@example.com',
            'mobile' => '09171234567',
            'password' => Hash::make('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branchUserId = DB::table('users')->insertGetId([
            'name' => 'Branch User',
            'firstname' => 'Branch',
            'lastname' => 'User',
            'email' => 'branch@example.com',
            'mobile' => '09171234568',
            'password' => Hash::make('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->parentUser = User::query()->findOrFail($parentUserId);
        $this->merchantUser = User::query()->findOrFail($branchUserId);

        Role::findOrCreate('partner', 'web');
        $this->parentUser->assignRole('partner');
        $this->merchantUser->assignRole('partner');

        $partnerId = DB::table('partners')->insertGetId([
            'user_id' => $this->parentUser->id,
            'restaurant_name' => 'Test Restaurant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->partnerId = $partnerId;

        DB::table('partner_location')->insert([
            [
                'id' => 10,
                'partner_id' => $partnerId,
                'address_1' => 'Downtown Branch',
                'city' => 'Davao City',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 11,
                'partner_id' => $partnerId,
                'address_1' => 'Uptown Branch',
                'city' => 'Davao City',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 99,
                'partner_id' => 999,
                'address_1' => 'Another Merchant Branch',
                'city' => 'Davao City',
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        MerchantBranchUser::query()->create([
            'user_id' => $this->merchantUser->id,
            'partner_id' => $partnerId,
            'partner_location_id' => 11,
            'created_by_user_id' => $this->parentUser->id,
            'active' => true,
        ]);
    }

    public function test_parent_login_returns_all_merchant_branches_for_selection(): void
    {
        $this->postMerchantLogin([], $this->parentUser)
            ->assertOk()
            ->assertJsonCount(2, 'branches')
            ->assertJsonPath('merchant_location_id', null)
            ->assertJsonPath('selected_branch', null)
            ->assertJsonPath('requires_branch_selection', true)
            ->assertJsonPath('merchant_access_type', 'parent')
            ->assertJsonPath('is_parent_merchant', true);
    }

    public function test_login_returns_only_the_users_designated_branch(): void
    {
        $this->postMerchantLogin()
            ->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonCount(1, 'branches')
            ->assertJsonPath('merchant_location_id', 11)
            ->assertJsonPath('selected_branch.id', 11)
            ->assertJsonPath('requires_branch_selection', false)
            ->assertJsonPath('merchant_access_type', 'branch')
            ->assertJsonPath('is_parent_merchant', false);
    }

    public function test_client_cannot_override_the_designated_branch(): void
    {
        $this->postMerchantLogin(['merchant_location_id' => 10])
            ->assertOk()
            ->assertJsonPath('merchant_location_id', 11)
            ->assertJsonPath('selected_branch.id', 11)
            ->assertJsonPath('requires_branch_selection', false);
    }

    public function test_login_is_denied_without_an_active_branch_assignment(): void
    {
        MerchantBranchUser::query()->where('user_id', $this->merchantUser->id)->update(['active' => false]);

        $this->postMerchantLogin()
            ->assertForbidden()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('message', 'No merchant or active merchant branch is assigned to this login. Please contact the merchant account owner.');
    }

    public function test_branch_middleware_ignores_client_branch_overrides(): void
    {
        $request = Request::create('/api/merchant/orders', 'GET', [
            'merchant_location_id' => 10,
            'store_location_id' => 10,
        ]);
        $request->setUserResolver(fn () => $this->merchantUser);

        $response = (new EnsureMerchantBranch)->handle($request, fn (Request $securedRequest) => response()->json([
            'merchant_location_id' => $securedRequest->integer('merchant_location_id'),
            'store_location_id' => $securedRequest->integer('store_location_id'),
            'assigned_branch_id' => $securedRequest->attributes->get('merchantBranch')->id,
        ]));

        $this->assertSame([
            'merchant_location_id' => 11,
            'store_location_id' => 11,
            'assigned_branch_id' => 11,
        ], $response->getData(true));
    }

    public function test_parent_middleware_accepts_an_owned_branch_selection(): void
    {
        $request = Request::create('/api/merchant/orders', 'GET', [
            'merchant_location_id' => 10,
        ]);
        $request->setUserResolver(fn () => $this->parentUser);

        $response = (new EnsureMerchantBranch)->handle($request, fn (Request $securedRequest) => response()->json([
            'access_type' => $securedRequest->attributes->get('merchantAccessType'),
            'branch_id' => $securedRequest->attributes->get('merchantBranch')->id,
        ]));

        $this->assertSame([
            'access_type' => 'parent',
            'branch_id' => 10,
        ], $response->getData(true));
    }

    public function test_staff_login_reports_role_permissions_and_only_the_assigned_branch(): void
    {
        $this->merchantUser->syncRoles(['cashier']);
        $this->postMerchantLogin(['merchant_location_id' => 10])
            ->assertOk()->assertJsonPath('staff_role', 'cashier')
            ->assertJsonPath('merchant_location_id', 11)->assertJsonCount(1, 'branches')
            ->assertJsonFragment(['branch.payments.record']);
    }

    public function test_staff_token_cannot_change_products_or_store_settings(): void
    {
        $this->merchantUser->syncRoles(['kitchen']);
        $token = $this->postMerchantLogin()->json('access_token');
        auth()->forgetGuards();
        $this->withToken($token)->postJson('/api/merchant/products/status/update', [])->assertForbidden();
        $this->withToken($token)->postJson('/api/merchant/toggle/store/online', [])->assertForbidden();
    }

    public function test_owner_can_list_published_statements_and_view_their_orders(): void
    {
        $published = StatementAccount::create([
            'reference' => 'SOA-202612-000001',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_PUBLISHED,
            'order_count' => 1,
            'period_start' => '2026-12-01 00:00:00',
            'period_end' => '2026-12-07 23:59:59',
            'total_amount' => 1250,
            'commission_amount' => 125,
            'merchant_net_amount' => 1125,
            'issued_at' => '2026-12-08 09:00:00',
        ]);
        $draft = StatementAccount::create([
            'reference' => 'SOA-DRAFT',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_DRAFT,
        ]);
        $foreign = StatementAccount::create([
            'reference' => 'SOA-OTHER-MERCHANT',
            'partner_id' => 999,
            'status' => StatementAccount::STATUS_PUBLISHED,
        ]);
        StatementAccount::create([
            'reference' => 'SOA-LEGACY',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_ISSUED_LEGACY,
            'issued_at' => '2026-11-08 09:00:00',
        ]);
        $published->items()->create([
            'order_id' => 9001,
            'order_number' => 'PH-9001',
            'payment_type' => 'cod',
            'funds_recipient' => 'merchant',
            'completed_at' => '2026-12-03 14:30:00',
            'quantity' => 2,
            'total_amount' => 1250,
            'commission_amount' => 125,
            'merchant_net_amount' => 1125,
        ]);

        $token = $this->postMerchantLogin(['merchant_location_id' => 10], $this->parentUser)
            ->assertOk()
            ->json('access_token');
        auth()->forgetGuards();

        $this->withHeader('X-Admin-Request', 'apiRequestHandle001')
            ->withToken($token)
            ->getJson('/api/merchant/statements')
            ->assertOk()
            ->assertJsonCount(2, 'statements')
            ->assertJsonPath('statements.0.reference', 'SOA-202612-000001')
            ->assertJsonPath('statements.1.reference', 'SOA-LEGACY');

        $this->withHeader('X-Admin-Request', 'apiRequestHandle001')
            ->withToken($token)
            ->getJson('/api/merchant/statements/'.$published->id)
            ->assertOk()
            ->assertJsonPath('statement.reference', 'SOA-202612-000001')
            ->assertJsonPath('statement.settlement.merchant_owes_centavos', 12500)
            ->assertJsonPath('statement.settlement.pahatud_owes_centavos', 0)
            ->assertJsonPath('statement.orders.0.order_number', 'PH-9001')
            ->assertJsonPath('statement.orders.0.merchant_net_amount', '1125.00');

        $this->getJson('/api/merchant/statements/'.$draft->id)->assertNotFound();
        $this->getJson('/api/merchant/statements/'.$foreign->id)->assertNotFound();
    }

    public function test_app_user_can_read_merchant_statements_without_write_access(): void
    {
        $this->merchantUser->syncRoles(['app_user']);
        $statement = StatementAccount::create([
            'reference' => 'SOA-APP-USER',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_PUBLISHED,
        ]);
        $token = $this->postMerchantLogin()->assertOk()->assertJsonPath('staff_role', 'app_user')
            ->assertJsonPath('selected_branch.id', 11)->json('access_token');
        auth()->forgetGuards();

        $this->withToken($token)->getJson('/api/merchant/statements')->assertOk()
            ->assertJsonPath('statements.0.id', $statement->id);
        $this->getJson('/api/merchant/statements/'.$statement->id)->assertOk();
        $this->postJson('/api/merchant/toggle/store/online')->assertForbidden();
    }

    public function test_app_user_can_process_orders_only_in_the_assigned_branch(): void
    {
        Schema::create('cart', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_location_address_id');
            $table->string('fulfillment_type');
        });
        Schema::create('order', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cart_id');
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('order_status_id');
            $table->unsignedBigInteger('booking_status_id')->nullable();
            $table->unsignedBigInteger('accepted_by_store_id')->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('store_accepted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('order_process', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('status_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        foreach ([11 => 11, 10 => 10, 12 => 11] as $orderId => $branchId) {
            $cartId = DB::table('cart')->insertGetId([
                'partner_location_address_id' => $branchId,
                'fulfillment_type' => Cart::FULFILLMENT_PICKUP,
            ]);
            DB::table('order')->insert([
                'id' => $orderId,
                'cart_id' => $cartId,
                'partner_id' => $this->partnerId,
                'order_status_id' => LibraryStatus::STATUS_ORDER_PLACED,
                'submitted_at' => now(),
            ]);
        }

        Queue::fake();
        $this->mock(MerchantOrderReceipt::class)->shouldReceive('printJob')->twice()->andReturn([]);
        $this->mock(RiderOfferDispatcher::class)->shouldReceive('cancelOrder')->once()->with(12);
        $this->merchantUser->syncRoles(['app_user']);
        $token = $this->postMerchantLogin()->assertOk()->json('access_token');
        auth()->forgetGuards();
        $this->withToken($token);

        foreach (['accept', 'ready-for-pickup', 'complete', 'cancel', 'reprint'] as $action) {
            $this->postJson('/api/merchant/orders/10/'.$action, [
                'action' => $action, 'store_location_id' => '10', 'message' => 'Customer requested cancellation.',
            ])->assertNotFound();
        }
        $this->assertDatabaseHas('order', [
            'id' => 10, 'store_accepted_at' => null, 'order_status_id' => LibraryStatus::STATUS_ORDER_PLACED,
        ]);

        $this->postJson('/api/merchant/orders/11/accept', [
            'action' => 'accept', 'store_location_id' => '11',
        ])->assertOk()->assertJsonPath('order_id', 11);
        $this->assertDatabaseHas('order', [
            'id' => 11, 'accepted_by_store_id' => 11,
            'order_status_id' => LibraryStatus::STATUS_PROCESSING,
        ]);
        $this->postJson('/api/merchant/orders/11/reprint')->assertOk()
            ->assertJsonPath('print_job.id', 'order-11-reprint');
        $this->postJson('/api/merchant/orders/11/ready-for-pickup')->assertOk()
            ->assertJsonPath('order_status_id', LibraryStatus::STATUS_READY_FOR_PICKUP);
        $this->postJson('/api/merchant/orders/11/complete')->assertOk()
            ->assertJsonPath('order_status_id', LibraryStatus::STATUS_COMPLETED);
        $this->postJson('/api/merchant/orders/11/accept', ['action' => 'complete'])->assertOk()
            ->assertJsonPath('order_status_id', LibraryStatus::STATUS_COMPLETED);
        $this->postJson('/api/merchant/orders/12/cancel', ['message' => 'Customer requested cancellation.'])
            ->assertOk()->assertJsonPath('order_status_id', LibraryStatus::STATUS_CANCELLED);
    }

    public function test_branch_login_cannot_read_owner_statements(): void
    {
        $statement = StatementAccount::create([
            'reference' => 'SOA-OWNER',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_PUBLISHED,
        ]);
        $token = $this->postMerchantLogin()->assertOk()->json('access_token');
        auth()->forgetGuards();

        $this->withToken($token)->getJson('/api/merchant/statements')->assertForbidden();
        $this->getJson('/api/merchant/statements/'.$statement->id)->assertForbidden();
        $this->getJson('/api/merchant/statements/awaiting-summary')->assertForbidden();
    }

    public function test_mobile_awaiting_soa_matches_the_web_dashboard_for_the_owner(): void
    {
        config(['checkout.convenience_fee_rate' => 0.05, 'checkout.vat_rate' => 0]);
        Schema::create('order', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('cart_id');
            $table->unsignedBigInteger('order_status_id');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('cart', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('partner_id');
            $table->unsignedBigInteger('partner_location_address_id');
            $table->string('order_no');
            $table->decimal('delivery_fee', 10, 2)->default(0);
        });
        Schema::create('cart_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cart_id');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->unsignedInteger('qty');
            $table->decimal('price', 10, 2);
            $table->decimal('price_comm_total', 10, 2);
            $table->text('variance_content')->default('a:0:{}');
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
        });

        $draft = StatementAccount::create([
            'reference' => 'SOA-DRAFT',
            'partner_id' => $this->partnerId,
            'status' => StatementAccount::STATUS_DRAFT,
        ]);
        $draft->items()->create(['order_id' => 3, 'order_number' => 'PH-3']);

        $orders = [
            [LibraryStatus::STATUS_DELIVERED, $this->partnerId, '2026-01-01', 10, 100, 12.50],
            [LibraryStatus::STATUS_COMPLETED, $this->partnerId, '2026-01-02', 11, 200, 25.25],
            [LibraryStatus::STATUS_COMPLETED, $this->partnerId, '2026-01-02', 10, 300, 30],
            [LibraryStatus::STATUS_CANCELLED, $this->partnerId, '2026-01-02', 10, 400, 40],
            [LibraryStatus::STATUS_ORDER_PLACED, $this->partnerId, '2026-01-02', 10, 500, 50],
            [LibraryStatus::STATUS_COMPLETED, 999, '2026-01-02', 10, 600, 60],
            [LibraryStatus::STATUS_COMPLETED, $this->partnerId, null, 10, 700, 70],
        ];
        foreach ($orders as $index => [$status, $partner, $submittedAt, $location, $price, $commission]) {
            $id = $index + 1;
            DB::table('cart')->insert([
                'id' => $id, 'partner_id' => $partner,
                'partner_location_address_id' => $location, 'order_no' => 'PH-'.$id,
                'delivery_fee' => match ($id) {
                    1 => 50.25,
                    2 => 0,
                    default => 100,
                },
            ]);
            DB::table('cart_details')->insert([
                'cart_id' => $id, 'qty' => 1, 'price' => $price, 'price_comm_total' => $commission,
            ]);
            DB::table('order')->insert([
                'id' => $id, 'partner_id' => $partner, 'cart_id' => $id,
                'order_status_id' => $status, 'submitted_at' => $submittedAt ? $submittedAt.' 12:00:00' : null,
            ]);
        }

        $token = $this->postMerchantLogin(['merchant_location_id' => 10], $this->parentUser)
            ->assertOk()
            ->json('access_token');
        auth()->forgetGuards();

        $mobile = $this->withToken($token)
            ->getJson('/api/merchant/statements/awaiting-summary?merchant_location_id=10')
            ->assertOk()
            ->json('record');
        $this->assertEquals([
            'grossRevenue' => 315,
            'commission' => 37.75,
            'netRevenue' => 277.25,
            'deliveryFees' => 50.25,
            'awaitingStatementOrders' => 2,
        ], $mobile);

        $web = $this->actingAs($this->parentUser, 'web')
            ->getJson('/api/merchant/dashboard/order/summary')
            ->assertOk()
            ->json('record');
        $this->assertSame($mobile, array_intersect_key($web, $mobile));

        Schema::create('cart_user_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cart_id');
        });
        foreach (['library_status', 'library_booking_status'] as $statusTable) {
            Schema::create($statusTable, function (Blueprint $table) {
                $table->id();
            });
        }

        $this->postJson('/api/merchant/order/search/list', [
            'dateFilter' => '2026-01-01 00:00:00 - 2026-01-01 23:59:59',
        ])->assertOk()
            ->assertJsonPath('totalSummary.total', '155.25')
            ->assertJsonPath('totalSummary.fee', '50.25')
            ->assertJsonPath('totalSummary.gross', '105.00')
            ->assertJsonPath('totalSummary.total_net', '92.50')
            ->assertJsonPath('orders.0.summary.gross', '105.00')
            ->assertJsonPath('orders.0.summary.net', '92.50');

        $this->travelTo(now()->setDate(2026, 1, 2)->setTime(13, 0), function () {
            $this->postJson('/api/merchant/order/search/list')
                ->assertOk()
                ->assertJsonCount(2, 'orders')
                ->assertJsonPath('totalSummary.total', '625.00')
                ->assertJsonPath('totalSummary.fee', '100.00')
                ->assertJsonPath('totalSummary.gross', '525.00')
                ->assertJsonPath('totalSummary.total_net', '469.75');
        });
    }

    private function postMerchantLogin(array $overrides = [], ?User $user = null)
    {
        $user ??= $this->merchantUser;

        return $this->withHeader('X-Admin-Request', 'apiRequestHandle001')
            ->postJson('/api/merchant/account/login', array_merge([
                'email' => $user->email,
                'password' => 'password',
            ], $overrides));
    }
}
