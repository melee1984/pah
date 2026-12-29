<?php

use App\Http\Controllers\Admin\BookingController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PartnerPromotionController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\PushNotificationController;
use App\Http\Controllers\Admin\RiderManagementController;
use App\Http\Controllers\Admin\SystemIncidentController;
use App\Http\Controllers\Booking\RequestController;
use App\Http\Controllers\Flower\FlowerstoreController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SystemStatusController;
use App\Http\Controllers\Customer\AccountController;
use App\Http\Controllers\Restaurant\PageController as RestaurantPageController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// require __DIR__.'/auth.php';

// -------------------------------------------------------
// PUBLIC ROUTES
// -------------------------------------------------------

/** 
 * Demo Gere
 */

Auth::routes(['verify' => true]);
Route::get('/login', [AccountController::class, 'loginPage'])->name('login');
Route::post('/login', [AccountController::class, 'login'])->middleware(['throttle:10,1', 'turnstile:customer_login']);
Route::get('/', [PageController::class, 'index'])->name('home');
Route::get('/location-restriction', [PageController::class, 'restriction'])->name('location.restriction')   ;
Route::get('/demo', [PageController::class, 'demoMap']);

Route::get('/imager', [\App\Http\Controllers\ImageController::class, 'image'])->name('cacheImage');
// Route::get('/image/size', [\App\Http\Controllers\ImageController::class, 'imageResize'])->name('image-resize');
Route::get('/image/size', [\App\Http\Controllers\ImageController::class, 'image'])->name('image-resize');

Route::get('/byplaceId', [\App\Http\Controllers\Map\DistanceController::class, 'getByPlaceId']);
Route::get('/distance', [\App\Http\Controllers\Map\DistanceController::class, 'getKilometerByCoodinates']);

Route::get('/sign-in/fb/complete', [\App\Http\Controllers\Api\User\AccessController::class, 'registerFB'])->name('user.registerFB');

Route::post('/search', [RestaurantPageController::class, 'search'])->name('search');
// Route::get('/restaurants/{search_string}', [RestaurantPageController::class, 'searchTag'])->name('search.tag');

Route::get('/home', [PageController::class, 'index'])->name('/');
Route::get('/app', [PageController::class, 'apps'])->name('apps.index');
Route::get('/about-us', [PageController::class, 'aboutus'])->name('aboutus');
Route::get('/looking-for-investor', [PageController::class, 'investor'])->name('investor');
Route::get('/be-partner', [PageController::class, 'bepartner'])->name('bepartner');

Route::get('/contact-us', [PageController::class, 'contactus'])->name('contactus');
Route::get('/privacy-policy', [PageController::class, 'privacypolicy'])->name('privacypolicy');
Route::get('/terms-of-use', [PageController::class, 'termsofuse'])->name('termsofuse');
Route::get('/fraud-prevention', [PageController::class, 'fraudprevention'])->name('fraudprevention');
Route::get('/payment-method', [PageController::class, 'paymentmethod'])->name('paymentmethod');
Route::get('/status', SystemStatusController::class)->name('system-status.index');

Route::get('/blog', [\App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/images/{image}', [\App\Http\Controllers\BlogController::class, 'image'])
    ->whereNumber('image')
    ->name('blog.images.show');
Route::get('/blog/{blogPost:slug}', [\App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');

// Frontend Restaurant
Route::get('/restaurant/{partner:slug}', [RestaurantPageController::class, 'view'])->name('restaurant.view');
// Route::get('/restaurants', [RestaurantPageController::class, 'show'])->name('restaurant.show');

// Flowerstore
Route::get('/flowerstore/{partner:slug}', [RestaurantPageController::class, 'view'])->name('flowerstore.view');
Route::get('/flowerstore', [FlowerstoreController::class, 'show'])->name('flowerstore.show');

// Errand
Route::get('/request/booking', [RequestController::class, 'index'])->name('new.bookings');
Route::get('/request-booking/completed', [\App\Http\Controllers\Booking\RequestController::class, 'success'])->name('booking.success');

// Category & Partner
Route::get('/category/{category}', [\App\Http\Controllers\CategoryController::class, 'bepartner'])->name('category.section');
Route::get('/partner/{partner}', [\App\Http\Controllers\PartnerController::class, 'bepartner'])->name('partner.section');

Route::post('newsletter/submit', [\App\Http\Controllers\NewsletterController::class, 'subscribe'])
    ->middleware(['throttle:5,1', 'turnstile:newsletter'])
    ->name('newsletter.submit');

// User Profile
Route::redirect('/user/profile', '/profile')->middleware('auth')->name('profile.home');

// API
Route::post('login/submit', [AccountController::class, 'login'])
    ->middleware(['throttle:10,1', 'turnstile:customer_login'])
    ->name('login.submit');
Route::post('contact/submit', [PageController::class, 'storeContact'])
    ->middleware(['throttle:5,1', 'turnstile:contact'])
    ->name('contact.submit');

Route::get('/restaurant/invitation/{token}', [\App\Http\Controllers\RestaurantInvitationController::class, 'show'])
    ->name('restaurant.invitation.show');
Route::post('/restaurant/invitation/{token}', [\App\Http\Controllers\RestaurantInvitationController::class, 'update'])
    ->middleware('throttle:10,1')
    ->name('restaurant.invitation.update');

// -------------------------------------------------------
// AGENT PORTAL
// -------------------------------------------------------

Route::get('/agent/register', [\App\Http\Controllers\Agent\RegistrationController::class, 'create'])->name('agent.register');
Route::post('/agent/register', [\App\Http\Controllers\Agent\RegistrationController::class, 'store'])
    ->middleware(['throttle:5,1', 'turnstile:agent_register'])
    ->name('agent.register.store');
Route::get('/agent/register/thank-you', [\App\Http\Controllers\Agent\RegistrationController::class, 'success'])
    ->name('agent.register.success');

Route::middleware('guest:agent')->group(function () {
    Route::get('/agent/login', [\App\Http\Controllers\Agent\AuthController::class, 'create'])->name('agent.login');
    Route::post('/agent/login', [\App\Http\Controllers\Agent\AuthController::class, 'store'])
        ->middleware(['throttle:5,1', 'turnstile:agent_login'])
        ->name('agent.login.store');
});

Route::prefix('agent')->name('agent.')->middleware('auth:agent')->group(function () {
    Route::get('/password/change', [\App\Http\Controllers\Agent\PasswordController::class, 'edit'])->name('password.edit');
    Route::post('/password/change', [\App\Http\Controllers\Agent\PasswordController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('password.update');

    Route::middleware('agent.password.changed')->group(function () {
        Route::get('/dashboard', \App\Http\Controllers\Agent\DashboardController::class)->name('dashboard');
        Route::get('/help', fn () => view('agent.help', ['agent' => auth('agent')->user()]))->name('help');
        Route::get('/restaurants', [\App\Http\Controllers\Agent\RestaurantController::class, 'index'])->name('restaurants.index');
        Route::get('/restaurants/enroll', [\App\Http\Controllers\Agent\RestaurantController::class, 'create'])->name('restaurants.create');
        Route::post('/restaurants', [\App\Http\Controllers\Agent\RestaurantController::class, 'store'])->name('restaurants.store');
        Route::get('/merchant-applications/{application}/edit', [\App\Http\Controllers\Agent\MerchantApplicationController::class, 'edit'])
            ->name('merchant-applications.edit');
        Route::put('/merchant-applications/{application}', [\App\Http\Controllers\Agent\MerchantApplicationController::class, 'update'])
            ->name('merchant-applications.update');
        Route::get('/restaurants/{restaurant}', [\App\Http\Controllers\RestaurantApplicationController::class, 'showAgent'])->name('restaurants.show');
        Route::put('/restaurants/{restaurant}', [\App\Http\Controllers\RestaurantApplicationController::class, 'updateAgent'])->name('restaurants.update');
        Route::post('/restaurants/{restaurant}/documents', [\App\Http\Controllers\RestaurantApplicationController::class, 'uploadAgent'])->name('restaurants.documents.store');
        Route::get('/restaurants/{restaurant}/documents/{document}', [\App\Http\Controllers\RestaurantApplicationController::class, 'documentAgent'])->name('restaurants.documents.show');
        Route::get('/reports', \App\Http\Controllers\Agent\ReportController::class)->name('reports.index');
        Route::get('/statements', [\App\Http\Controllers\Agent\StatementAccountController::class, 'index'])->name('statements.index');
        Route::get('/statements/{statement}', [\App\Http\Controllers\Agent\StatementAccountController::class, 'show'])->name('statements.show');
    });

    Route::post('/logout', [\App\Http\Controllers\Agent\AuthController::class, 'destroy'])->name('logout');
});


// -------------------------------------------------------
// LOGGED IN USER ROUTES
// -------------------------------------------------------
Route::middleware('auth')->group(function () {

    Route::redirect('/account', '/dashboard')->name('dashboard');

    Route::get('/profile', [AccountController::class, 'profile'])->name('profile.edit');
    Route::patch('/profile', [AccountController::class, 'updateProfile'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Checkout
    Route::get('/checkout', [\App\Http\Controllers\Checkout\PageController::class, 'index'])->name('checkout.index');
    Route::get('checkout/{cart:order_no}/success', [\App\Http\Controllers\Api\CartController::class, 'success'])->name('checkout.success');

    // Dashboard & Bookings
    Route::get('/dashboard', [AccountController::class, 'dashboard'])->name('profile.dashboard');
    Route::get('/profile/bookings', [\App\Http\Controllers\Booking\RequestController::class, 'bookings'])->name('profile.bookings');

    // Orders
    Route::get('/profile/orders', [\App\Http\Controllers\Order\OrderHistoryController::class, 'index'])->name('profile.orders');
    Route::get('/profile/order/{cart:order_no}', [\App\Http\Controllers\Order\OrderHistoryController::class, 'view'])->name('profile.orders.view');

    Route::get('/profile/support', [AccountController::class, 'support'])->name('profile.support');
    Route::post('/logout', [AccountController::class, 'logout'])->name('logout');
    Route::get('/logout', fn () => redirect()->route('profile.dashboard'));
});


// -------------------------------------------------------
// ADMIN PANEL
// -------------------------------------------------------

Route::get('/data/login', [DashboardController::class, 'login']);
Route::post('/data/dashboard/login/submit', [DashboardController::class, 'validateLogin'])
    ->middleware(['throttle:10,1', 'turnstile:admin_login'])
    ->name('dashboard.login.submit');
Route::get('/data/dashboard/logout', [DashboardController::class, 'logout'])->name('dashboard.logout');

Route::middleware('admin')->group(function () {

    Route::middleware('admin.manage')->group(function () {
        Route::get('data/dashboard/ride-requests', \App\Http\Controllers\Admin\TaxiRideController::class)->name('dashboard.taxi-rides');
        Route::get('data/dashboard/blog', [\App\Http\Controllers\Admin\BlogPostController::class, 'index'])->name('dashboard.blog.index');
        Route::get('data/dashboard/blog/create', [\App\Http\Controllers\Admin\BlogPostController::class, 'create'])->name('dashboard.blog.create');
        Route::post('data/dashboard/blog', [\App\Http\Controllers\Admin\BlogPostController::class, 'store'])->name('dashboard.blog.store');
        Route::post('data/dashboard/blog/uploads', [\App\Http\Controllers\Admin\BlogUploadController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('dashboard.blog.uploads.store');
        Route::get('data/dashboard/blog/uploads/{upload}', [\App\Http\Controllers\Admin\BlogUploadController::class, 'show'])->name('dashboard.blog.uploads.show');
        Route::delete('data/dashboard/blog/uploads/{upload}', [\App\Http\Controllers\Admin\BlogUploadController::class, 'destroy'])->name('dashboard.blog.uploads.destroy');
        Route::get('data/dashboard/blog/{blogPost}/edit', [\App\Http\Controllers\Admin\BlogPostController::class, 'edit'])->name('dashboard.blog.edit');
        Route::put('data/dashboard/blog/{blogPost}', [\App\Http\Controllers\Admin\BlogPostController::class, 'update'])->name('dashboard.blog.update');
        Route::patch('data/dashboard/blog/{blogPost}/publish', [\App\Http\Controllers\Admin\BlogPostController::class, 'publish'])->name('dashboard.blog.publish');
        Route::patch('data/dashboard/blog/{blogPost}/unpublish', [\App\Http\Controllers\Admin\BlogPostController::class, 'unpublish'])->name('dashboard.blog.unpublish');
        Route::delete('data/dashboard/blog/{blogPost}', [\App\Http\Controllers\Admin\BlogPostController::class, 'destroy'])->name('dashboard.blog.destroy');
        Route::get('data/dashboard/managers', [\App\Http\Controllers\Admin\ManagerController::class, 'index'])->name('dashboard.managers.index');
        Route::post('data/dashboard/managers', [\App\Http\Controllers\Admin\ManagerController::class, 'store'])->name('dashboard.managers.store');
        Route::put('data/dashboard/managers/{manager}', [\App\Http\Controllers\Admin\ManagerController::class, 'update'])->name('dashboard.managers.update');
        Route::delete('data/dashboard/managers/{manager}', [\App\Http\Controllers\Admin\ManagerController::class, 'destroy'])->name('dashboard.managers.destroy');
        Route::get('data/dashboard/system-status', [SystemIncidentController::class, 'index'])->name('dashboard.system-status.index');
        Route::post('data/dashboard/system-status', [SystemIncidentController::class, 'store'])->name('dashboard.system-status.store');
        Route::put('data/dashboard/system-status/{systemIncident}', [SystemIncidentController::class, 'update'])->name('dashboard.system-status.update');
        Route::get('data/dashboard/cities', [\App\Http\Controllers\Admin\CityController::class, 'index'])->name('dashboard.cities.index');
        Route::post('data/dashboard/cities', [\App\Http\Controllers\Admin\CityController::class, 'store'])->name('dashboard.cities.store');
        Route::put('data/dashboard/cities/{city}', [\App\Http\Controllers\Admin\CityController::class, 'update'])->name('dashboard.cities.update');
        Route::delete('data/dashboard/cities/{city}', [\App\Http\Controllers\Admin\CityController::class, 'destroy'])->name('dashboard.cities.destroy');
        Route::get('data/dashboard/payment-gateways', [PaymentGatewayController::class, 'index'])->name('dashboard.payment-gateways.index');
        Route::post('data/dashboard/payment-gateways', [PaymentGatewayController::class, 'store'])->name('dashboard.payment-gateways.store');
        Route::put('data/dashboard/payment-gateways/{paymentGateway}', [PaymentGatewayController::class, 'update'])->name('dashboard.payment-gateways.update');
    });

    Route::middleware('roles.manage')->group(function () {
        Route::get('data/dashboard/user-roles', [\App\Http\Controllers\Admin\UserRoleController::class, 'index'])->name('dashboard.user-roles.index');
        Route::put('data/dashboard/user-roles/{user}', [\App\Http\Controllers\Admin\UserRoleController::class, 'update'])->name('dashboard.user-roles.update');
    });

    Route::get('data/dashboard', [DashboardController::class, 'index'])->name('dashboard.data');
    Route::get('data/dashboard/orders', [DashboardController::class, 'orders'])->name('dashboard.orders');
    Route::get(
        'data/dashboard/orders/deliveries/{delivery}/proofs/{proof}',
        [\App\Http\Controllers\Api\Admin\OrderController::class, 'viewDeliveryProof']
    )->name('dashboard.orders.delivery-proof');
    Route::get('data/dashboard/orders/{order}', [\App\Http\Controllers\OrderDetailsController::class, 'admin'])
        ->whereNumber('order')
        ->name('dashboard.orders.show');
    Route::get('data/dashboard/bookings', [DashboardController::class, 'bookings'])->name('dashboard.bookings');

    Route::get('data/dashboard/booking/add', [BookingController::class, 'index'])->name('dashboard.booking.add');

    Route::get('data/dashboard/settings', [DashboardController::class, 'index'])->name('dashboard.settings');
    Route::get('data/dashboard/available-riders', [RiderManagementController::class, 'available'])
        ->name('dashboard.riders.available');
    Route::get('data/dashboard/riders', [RiderManagementController::class, 'index'])->name('dashboard.rider');
    Route::get('data/dashboard/rider-wallets', [RiderManagementController::class, 'wallets'])
        ->name('dashboard.rider-wallets');
    Route::get('data/dashboard/riders/{rider}', [RiderManagementController::class, 'show'])->name('dashboard.riders.show');
    Route::get('data/dashboard/rider-applications/{application}/documents/{document}', [RiderManagementController::class, 'applicationDocument'])
        ->name('dashboard.rider-applications.documents.show');
    Route::post('data/dashboard/rider-applications/{application}/approve', [RiderManagementController::class, 'approveApplication'])
        ->middleware('throttle:10,1')
        ->name('dashboard.rider-applications.approve');
    Route::post('data/dashboard/rider-applications/{application}/decline', [RiderManagementController::class, 'declineApplication'])
        ->middleware('throttle:10,1')
        ->name('dashboard.rider-applications.decline');
    Route::patch('data/dashboard/riders/{rider}/taxi-enrollment', [RiderManagementController::class, 'updateTaxiEnrollment'])
        ->middleware('admin.manage')
        ->name('dashboard.riders.taxi-enrollment');
    Route::post('data/dashboard/riders/{rider}/approve', [RiderManagementController::class, 'approve'])
        ->middleware('throttle:10,1')
        ->name('dashboard.riders.approve');
    Route::post('data/dashboard/riders/{rider}/archive', [RiderManagementController::class, 'archive'])
        ->middleware('throttle:10,1')
        ->name('dashboard.riders.archive');
    Route::post('data/dashboard/riders/{rider}/restore', [RiderManagementController::class, 'restore'])
        ->middleware('throttle:10,1')
        ->name('dashboard.riders.restore');
    Route::post('data/dashboard/riders/{rider}/credits', [RiderManagementController::class, 'adjustCredits'])
        ->middleware('throttle:20,1')
        ->name('dashboard.riders.credits');
    Route::get('data/dashboard/rider-top-ups/{topUp}/proof', [RiderManagementController::class, 'viewTopUpProof'])
        ->name('dashboard.rider-top-ups.proof');
    Route::post('data/dashboard/rider-top-ups/{topUp}/approve', [RiderManagementController::class, 'approveTopUp'])
        ->middleware('throttle:20,1')
        ->name('dashboard.rider-top-ups.approve');
    Route::get('data/dashboard/users', [DashboardController::class, 'memberlist'])->name('dashboard.user');
    Route::get('data/dashboard/merchant', [DashboardController::class, 'merchantlist'])->name('dashboard.merchant');
    Route::get('data/dashboard/merchant/{partner:id}/settings', [DashboardController::class, 'merchantSettings'])
        ->name('dashboard.merchant.settings');
    Route::get('data/dashboard/merchant-applications', [\App\Http\Controllers\Admin\MerchantApplicationController::class, 'index'])
        ->name('dashboard.merchant-applications.index');
    Route::get('data/dashboard/merchant-applications/{application:id}', [\App\Http\Controllers\Admin\MerchantApplicationController::class, 'show'])
        ->name('dashboard.merchant-applications.show');
    Route::post('data/dashboard/merchant-applications/{application:id}/approve', [\App\Http\Controllers\Admin\MerchantApplicationController::class, 'approve'])
        ->middleware('throttle:10,1')
        ->name('dashboard.merchant-applications.approve');
    Route::post('data/dashboard/merchant-applications/{application:id}/decline', [\App\Http\Controllers\Admin\MerchantApplicationController::class, 'decline'])
        ->middleware('throttle:10,1')
        ->name('dashboard.merchant-applications.decline');
    Route::resource('data/dashboard/promotions', PartnerPromotionController::class)
        ->except('show')
        ->names('dashboard.promotions');
    Route::post('data/dashboard/promotions/{promotion}/approve', [PartnerPromotionController::class, 'approve'])
        ->name('dashboard.promotions.approve');
    Route::post('data/dashboard/promotions/{promotion}/reject', [PartnerPromotionController::class, 'reject'])
        ->name('dashboard.promotions.reject');
    Route::resource('data/dashboard/coupons', CouponController::class)
        ->except('show')
        ->names('dashboard.coupons');
    Route::get('data/dashboard/push-notifications', [PushNotificationController::class, 'index'])
        ->name('dashboard.push-notifications.index');
    Route::get('data/dashboard/push-notifications/create', [PushNotificationController::class, 'create'])
        ->name('dashboard.push-notifications.create');
    Route::post('data/dashboard/push-notifications/preview', [PushNotificationController::class, 'storePreview'])
        ->middleware('throttle:20,1')
        ->name('dashboard.push-notifications.store-preview');
    Route::get('data/dashboard/push-notifications/{notification}/preview', [PushNotificationController::class, 'preview'])
        ->name('dashboard.push-notifications.preview');
    Route::post('data/dashboard/push-notifications/{notification}/confirm', [PushNotificationController::class, 'confirm'])
        ->middleware('throttle:10,1')
        ->name('dashboard.push-notifications.confirm');
    Route::delete('data/dashboard/push-notifications/{notification}/draft', [PushNotificationController::class, 'destroyDraft'])
        ->name('dashboard.push-notifications.destroy-draft');
    Route::get('data/dashboard/push-notifications/{notification}', [PushNotificationController::class, 'show'])
        ->name('dashboard.push-notifications.show');
    Route::get('data/dashboard/merchant/{restaurant:id}/application', [\App\Http\Controllers\Admin\RestaurantApplicationReviewController::class, 'show'])->name('dashboard.merchant.application.show');
    Route::post('data/dashboard/merchant/{restaurant:id}/application', [\App\Http\Controllers\Admin\RestaurantApplicationReviewController::class, 'application'])->name('dashboard.merchant.application.review');
    Route::post('data/dashboard/merchant/{restaurant:id}/documents/{document}/review', [\App\Http\Controllers\Admin\RestaurantApplicationReviewController::class, 'document'])->name('dashboard.merchant.documents.review');
    Route::get('data/dashboard/merchant/{partner}/documents', [\App\Http\Controllers\Api\Admin\MerchantController::class, 'enrollmentDocuments'])
        ->name('dashboard.merchant.documents.index');
    Route::get('data/dashboard/merchant/{partner}/documents/{document}', [\App\Http\Controllers\Api\Admin\MerchantController::class, 'viewEnrollmentDocument'])
        ->name('dashboard.merchant.documents.show');
    Route::get('data/dashboard/agents', [\App\Http\Controllers\Admin\AgentController::class, 'index'])->name('dashboard.agents.index');
    Route::get('data/dashboard/agents/{agent}', [\App\Http\Controllers\Admin\AgentController::class, 'show'])->name('dashboard.agents.show');
    Route::post('data/dashboard/agents', [\App\Http\Controllers\Admin\AgentController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('dashboard.agents.store');
    Route::post('data/dashboard/agents/{agent}/approve', [\App\Http\Controllers\Admin\AgentController::class, 'approve'])
        ->middleware('throttle:10,1')
        ->name('dashboard.agents.approve');
    Route::post('data/dashboard/agents/{agent}/decline', [\App\Http\Controllers\Admin\AgentController::class, 'decline'])
        ->middleware('throttle:10,1')
        ->name('dashboard.agents.decline');

    Route::get('data/dashboard/report/orders', [DashboardController::class, 'reportOrder'])->name('dashboard.report.orders');
    Route::get('data/dashboard/report/bookings', [DashboardController::class, 'index'])->name('dashboard.report.bookings');
    Route::get('data/dashboard/report/riders', \App\Http\Controllers\Admin\RiderCommissionReportController::class)->name('dashboard.report.riders');
    Route::get('data/dashboard/report/agent', \App\Http\Controllers\Admin\AgentCommissionReportController::class)->name('dashboard.report.agents');
    Route::get('data/dashboard/agent-statements', [\App\Http\Controllers\Admin\AgentStatementAccountController::class, 'index'])->name('dashboard.agent-statements.index');
    Route::post('data/dashboard/agent-statements', [\App\Http\Controllers\Admin\AgentStatementAccountController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('dashboard.agent-statements.store');
    Route::post('data/dashboard/agent-statements/{statement}/publish', [\App\Http\Controllers\Admin\AgentStatementAccountController::class, 'publish'])
        ->middleware('throttle:20,1')
        ->name('dashboard.agent-statements.publish');
    Route::delete('data/dashboard/agent-statements/{statement}', [\App\Http\Controllers\Admin\AgentStatementAccountController::class, 'destroy'])
        ->name('dashboard.agent-statements.destroy');
    Route::get('data/dashboard/agent-statements/{statement}', [\App\Http\Controllers\Admin\AgentStatementAccountController::class, 'show'])->name('dashboard.agent-statements.show');
    Route::get('data/dashboard/report/favorites', \App\Http\Controllers\Admin\FavoriteReportController::class)->name('dashboard.report.favorites');
    Route::get('data/dashboard/report/user-rewards', \App\Http\Controllers\Admin\UserRewardReportController::class)->name('dashboard.report.user-rewards');
    Route::get('data/dashboard/statements', [\App\Http\Controllers\Admin\StatementAccountController::class, 'index'])->name('dashboard.statements.index');
    Route::post('data/dashboard/statements', [\App\Http\Controllers\Admin\StatementAccountController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('dashboard.statements.store');
    Route::post('data/dashboard/statements/{statement}/publish', [\App\Http\Controllers\Admin\StatementAccountController::class, 'publish'])
        ->middleware('throttle:20,1')
        ->name('dashboard.statements.publish');
    Route::delete('data/dashboard/statements/{statement}', [\App\Http\Controllers\Admin\StatementAccountController::class, 'destroy'])
        ->name('dashboard.statements.destroy');
    Route::get('data/dashboard/statements/{statement}', [\App\Http\Controllers\Admin\StatementAccountController::class, 'show'])->name('dashboard.statements.show');

    // Auto-login as merchant
    Route::get('merchant/aulogin/{id}', function ($loginId, \Illuminate\Http\Request $request, \App\Services\AdminCityScope $cityScope) {

        $partner = \App\Partners::query()->where('user_id', $loginId)->firstOrFail();
        $cityScope->authorizePartner($partner);

        \Illuminate\Support\Facades\Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $user = \App\User::findOrFail($loginId);
        \Illuminate\Support\Facades\Auth::login($user, true);

        return redirect()->route('merchant.dashboard.index');
    });
});

// -------------------------------------------------------
// MERCHANT DASHBOARD
// -------------------------------------------------------

Route::get('/login/{social}', [\App\Http\Controllers\SocialLoginController::class, 'getSocialRedirect']);
Route::get('/login/{social}/callback', [\App\Http\Controllers\SocialLoginController::class, 'getSocialCallback']);

Route::get('/merchant/dashboard/login', [\App\Http\Controllers\Merchant\DashboardController::class, 'login'])->name('merchant.dashboard.login');
Route::get('/merchant/login', [\App\Http\Controllers\Merchant\DashboardController::class, 'login'])->name('merchant.login');
Route::get('/merchant/register', [\App\Http\Controllers\MerchantApplicationController::class, 'create'])->name('merchant.register');
Route::get('/merchant/register/request-link', [\App\Http\Controllers\MerchantApplicationController::class, 'requestLink'])
    ->name('merchant.register.request-link');
Route::post('/merchant/register/request-link', [\App\Http\Controllers\MerchantApplicationController::class, 'resendLink'])
    ->middleware('throttle:5,1')
    ->name('merchant.register.resend-link');
Route::get('/merchant/terms-and-conditions', [\App\Http\Controllers\MerchantApplicationController::class, 'terms'])
    ->name('merchant.terms');
Route::get('/merchant/register/thank-you', [\App\Http\Controllers\MerchantApplicationController::class, 'success'])
    ->name('merchant.register.success');

Route::get('/merchant/forgot', [\App\Http\Controllers\Merchant\DashboardController::class, 'forgot'])->name('merchant.forgot');
Route::get('/merchant/reset', [\App\Http\Controllers\Merchant\DashboardController::class, 'forgot'])->name('merchant.reset');
Route::get('/merchant/logout', [\App\Http\Controllers\Merchant\DashboardController::class, 'logout'])->name('merchant.logout');
Route::get('/merchant/setpassword', [\App\Http\Controllers\Merchant\DashboardController::class, 'setPassword'])->name('merchant.setPassword');

Route::post('/merchant/dashboard/login/submit', [\App\Http\Controllers\Merchant\DashboardController::class, 'validateLogin'])
    ->middleware(['throttle:10,1', 'turnstile:merchant_login'])
    ->name('merchant.login.submit');
Route::post('/merchant/register/submit', [\App\Http\Controllers\MerchantApplicationController::class, 'store'])
    ->middleware(['throttle:5,1', 'turnstile:merchant_application'])
    ->name('merchant.register.submit');
Route::post('/merchant/reset/submit', [\App\Http\Controllers\Merchant\DashboardController::class, 'reset'])->name('merchant.reset.submit');

Route::get('/merchant/reset-password/{token}', [\App\Http\Controllers\Merchant\DashboardController::class, 'showPasswordResetForm']);
Route::post('/merchant/reset-password/{token}', [\App\Http\Controllers\Merchant\DashboardController::class, 'resetPassword']);

Route::middleware('merchant')->group(function () {

    Route::get('merchant/staff', [\App\Http\Controllers\Merchant\StaffController::class, 'index'])->name('merchant.staff.index');
    Route::post('merchant/staff/pos/quote', [\App\Http\Controllers\Merchant\StaffController::class, 'quote'])->name('merchant.staff.quote');
    Route::post('merchant/staff/orders', [\App\Http\Controllers\Merchant\StaffController::class, 'store'])->name('merchant.staff.store');
    Route::get('merchant/staff/history', [\App\Http\Controllers\Merchant\StaffController::class, 'history'])->name('merchant.staff.history');
    Route::get('merchant/staff/data', [\App\Http\Controllers\Merchant\StaffController::class, 'data'])->name('merchant.staff.data');
    Route::post('merchant/staff/orders/{order}/transition', [\App\Http\Controllers\Merchant\StaffController::class, 'transition'])->whereNumber('order')->name('merchant.staff.transition');
    Route::post('merchant/staff/bills/{bill}/release', [\App\Http\Controllers\Merchant\StaffController::class, 'release'])->whereNumber('bill')->name('merchant.staff.release');
    Route::get('merchant/staff/bills/{bill}/receipt', [\App\Http\Controllers\Merchant\StaffController::class, 'receipt'])->whereNumber('bill')->name('merchant.staff.receipt');
    Route::post('merchant/staff/bills/{bill}/payment/quickpay/cancel', [\App\Http\Controllers\Merchant\StaffController::class, 'cancelQuickPay'])
        ->whereNumber('bill')->name('merchant.staff.quickpay.cancel');
    Route::post('merchant/staff/bills/{bill}/payment/quickpay/status', [\App\Http\Controllers\Merchant\StaffController::class, 'quickPayStatus'])
        ->whereNumber('bill')->middleware('throttle:30,1')->name('merchant.staff.quickpay.status');
    Route::post('merchant/staff/bills/{bill}/payment', [\App\Http\Controllers\Merchant\StaffController::class, 'payment'])->whereNumber('bill')->name('merchant.staff.payment');
    Route::patch('merchant/staff/tables/{table}', [\App\Http\Controllers\Merchant\StaffController::class, 'table'])->whereNumber('table')->name('merchant.staff.table');

    Route::get('merchant/password/change', [\App\Http\Controllers\Merchant\PasswordController::class, 'edit'])->name('merchant.password.edit');
    Route::post('merchant/password/change', [\App\Http\Controllers\Merchant\PasswordController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('merchant.password.update');

    Route::get('merchant/verify-status', [\App\Http\Controllers\Merchant\DashboardController::class, 'verification'])->name('merchant.status');
    Route::get('merchant/application', [\App\Http\Controllers\RestaurantApplicationController::class, 'showMerchant'])->name('merchant.application.show');
    Route::put('merchant/application', [\App\Http\Controllers\RestaurantApplicationController::class, 'updateMerchant'])->name('merchant.application.update');
    Route::post('merchant/application/documents', [\App\Http\Controllers\RestaurantApplicationController::class, 'uploadMerchant'])->name('merchant.application.documents.store');
    Route::get('merchant/application/documents/{document}', [\App\Http\Controllers\RestaurantApplicationController::class, 'documentMerchant'])->name('merchant.application.documents.show');
    Route::get('merchant/dashboard', [\App\Http\Controllers\Merchant\DashboardController::class, 'index'])->name('merchant.dashboard.index');
    Route::get('merchant/help', [\App\Http\Controllers\Merchant\DashboardController::class, 'help'])->name('merchant.help');

    Route::get('merchant/products', [\App\Http\Controllers\Merchant\ItemsController::class, 'index'])->name('merchant.dashboard.product');
    Route::get('merchant/product/{product}/edit', [\App\Http\Controllers\Merchant\ItemsController::class, 'edit'])->name('merchant.dashboard.product.edit');

    Route::get('merchant/products-addons', [\App\Http\Controllers\Merchant\ItemsController::class, 'productaddons'])->name('merchant.dashboard.product-addons');

    Route::get('merchant/orders', [\App\Http\Controllers\Merchant\OrderController::class, 'index'])->name('merchant.dashboard.orders');
    Route::get(
        'merchant/orders/deliveries/{delivery}/proofs/{proof}',
        [\App\Http\Controllers\Api\Merchant\OrderController::class, 'viewDeliveryProof']
    )->name('merchant.orders.delivery-proof');
    Route::get('merchant/orders/{order}', [\App\Http\Controllers\OrderDetailsController::class, 'merchant'])
        ->whereNumber('order')
        ->name('merchant.orders.show');
    Route::get('merchant/previous-orders', [\App\Http\Controllers\Merchant\OrderController::class, 'previous'])->name('merchant.dashboard.previous-order');

    // Settings
    Route::get('merchant/location', [\App\Http\Controllers\Merchant\LocationController::class, 'index'])->name('merchant.dashboard.location');
    Route::get('merchant/tables', [\App\Http\Controllers\Merchant\LocationController::class, 'tables'])->name('merchant.dashboard.tables');
    Route::get('merchant/users', [\App\Http\Controllers\Merchant\UserController::class, 'index'])->name('merchant.dashboard.users.index');
    Route::post('merchant/users', [\App\Http\Controllers\Merchant\UserController::class, 'store'])->name('merchant.dashboard.users.store');
    Route::patch('merchant/users/{merchantUser}', [\App\Http\Controllers\Merchant\UserController::class, 'update'])->name('merchant.dashboard.users.update');
    Route::get('merchant/category', [\App\Http\Controllers\Merchant\CategoryController::class, 'index'])->name('merchant.dashboard.category');
    Route::get('merchant/settings', [\App\Http\Controllers\Merchant\SettingsController::class, 'index'])->name('merchant.dashboard.settings');
    Route::get('merchant/voucher', [\App\Http\Controllers\Merchant\VoucherController::class, 'index'])->name('merchant.dashboard.voucher');
    Route::get('merchant/promotions/coupons/create', [\App\Http\Controllers\Merchant\CouponController::class, 'create'])->name('merchant.dashboard.coupons.create');
    Route::post('merchant/promotions/coupons', [\App\Http\Controllers\Merchant\CouponController::class, 'store'])->name('merchant.dashboard.coupons.store');
    Route::get('merchant/promotions/coupons/{coupon}/edit', [\App\Http\Controllers\Merchant\CouponController::class, 'edit'])->name('merchant.dashboard.coupons.edit');
    Route::put('merchant/promotions/coupons/{coupon}', [\App\Http\Controllers\Merchant\CouponController::class, 'update'])->name('merchant.dashboard.coupons.update');
    Route::delete('merchant/promotions/coupons/{coupon}', [\App\Http\Controllers\Merchant\CouponController::class, 'destroy'])->name('merchant.dashboard.coupons.destroy');
    Route::resource('merchant/promotions', \App\Http\Controllers\Merchant\PartnerPromotionController::class)
        ->except('show')
        ->names('merchant.dashboard.promotions');

    // Reports
    Route::get('merchant/report-sales-for-today', [\App\Http\Controllers\Merchant\ReportController::class, 'today'])->name('merchant.dashboard.report.salestoday');
    Route::get('merchant/report-sales', [\App\Http\Controllers\Merchant\ReportController::class, 'salesReport'])->name('merchant.dashboard.report.report');
    Route::get('merchant/soa', [\App\Http\Controllers\Merchant\ReportController::class, 'soa'])->name('merchant.dashboard.report.soa');
    Route::get('merchant/soa/{statement}', [\App\Http\Controllers\Merchant\ReportController::class, 'statement'])->name('merchant.dashboard.report.soa.show');
    Route::get('profile/soa', [\App\Http\Controllers\Merchant\ReportController::class, 'soa'])->name('profile.report.soa');
});

// Support data is always authenticated; admin routes also enforce the existing admin role.
Route::middleware('auth')->prefix('support')->name('support.')->group(function () {
    $controller = \App\Http\Controllers\Support\TicketController::class;
    Route::get('options', [$controller, 'options'])->name('options');
    Route::get('orders', [$controller, 'orders'])->name('orders');
    Route::get('alerts', [$controller, 'alerts'])->name('alerts');
    Route::get('tickets', [$controller, 'index'])->name('index');
    Route::post('tickets', [$controller, 'store'])->middleware('throttle:10,1')->name('store');
    Route::get('tickets/{ticket}', [$controller, 'show'])->name('show');
    Route::post('tickets/{ticket}/replies', [$controller, 'reply'])->middleware('throttle:20,1')->name('reply');
    Route::get('tickets/{ticket}/attachments/{attachment}', [$controller, 'attachment'])->name('attachment');
});
Route::middleware('auth')->prefix('data/dashboard/support')->name('support.admin.')->group(function () {
    $controller = \App\Http\Controllers\Support\TicketController::class;
    Route::get('/', [$controller, 'page'])->name('index');
    Route::get('options', [$controller, 'options'])->name('options');
    Route::get('alerts', [$controller, 'alerts'])->name('alerts');
    Route::get('tickets', [$controller, 'index'])->name('tickets');
    Route::get('tickets/{ticket}', [$controller, 'show'])->name('show');
    Route::patch('tickets/{ticket}', [$controller, 'update'])->name('update');
    Route::post('tickets/{ticket}/replies', [$controller, 'reply'])->middleware('throttle:30,1')->name('reply');
    Route::get('tickets/{ticket}/attachments/{attachment}', [$controller, 'attachment'])->name('attachment');
});
