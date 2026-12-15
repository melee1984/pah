<?php

use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Mobile\AccountSummaryController;
use App\Http\Controllers\Api\Mobile\Booking\AddressesController as MobileBookingAddressesController;
use App\Http\Controllers\Api\Mobile\Booking\BookingController as MobileBookingController;
use App\Http\Controllers\Api\Mobile\CartController as MobileCartController;
use App\Http\Controllers\Api\Mobile\CheckoutController as MobileCheckoutController;
use App\Http\Controllers\Api\Mobile\DeliveryPaymentController;
use App\Http\Controllers\Api\Mobile\FavoriteController;
use App\Http\Controllers\Api\Mobile\HomeController as MobileHomeController;
use App\Http\Controllers\Api\Mobile\OrderController as MobileOrderController;
use App\Http\Controllers\Api\Mobile\ResourcesController;
use App\Http\Controllers\Api\Mobile\RestaurantReviewController;
use App\Http\Controllers\Api\Mobile\RewardController;
use App\Http\Controllers\Api\Mobile\Rider\OrderController as RiderOrderController;
use App\Http\Controllers\Api\Mobile\UserController as MobileUserController;
use App\Http\Controllers\Api\User\AccessController;
use App\Http\Controllers\Api\User\AccountRecoveryController;
use App\Http\Controllers\Api\V1\User\CommunicationController as V1UserCommunicationController;
use App\Http\Controllers\Map\DistanceController;
use Illuminate\Support\Facades\Route;

// ----------------------------------------------------------------------
// MOBILE API (User App)
// ----------------------------------------------------------------------

Route::group(['middleware' => 'isRequest'], function () {
    Route::prefix('v1/user')->middleware('auth:api')->group(function () {
        Route::prefix('orders/{order}/payment')->whereNumber('order')->middleware('throttle:20,1')->group(function () {
            Route::get('/', [DeliveryPaymentController::class, 'customer'])->defaults('operation', 'show');
            Route::post('/', [DeliveryPaymentController::class, 'customer'])->defaults('operation', 'start');
            Route::post('status', [DeliveryPaymentController::class, 'customer'])->defaults('operation', 'refresh');
        });

        Route::get('conversations', [V1UserCommunicationController::class, 'conversations']);
        Route::get('conversations/{conversation}', [V1UserCommunicationController::class, 'conversation']);
        Route::get('conversations/{conversation}/messages', [V1UserCommunicationController::class, 'messages']);
        Route::post('conversations/{conversation}/messages', [V1UserCommunicationController::class, 'sendMessage']);
        Route::post('conversations/{conversation}/attachments', [V1UserCommunicationController::class, 'uploadAttachment']);
        Route::post('conversations/{conversation}/read', [V1UserCommunicationController::class, 'markConversationRead']);
    });

    Route::group(['prefix' => 'mobile'], function () {

        Route::get('home', [MobileHomeController::class, 'home']);
        Route::get('restaurants', [MobileHomeController::class, 'list']);
        Route::get('data/dashboard', [ResourcesController::class, 'getDashboardData']);
        Route::get('promotions', [ResourcesController::class, 'getPromoBanner']);
        Route::get('restaurant/search', [MobileHomeController::class, 'search']);
        Route::get('restaurant/reviews', [RestaurantReviewController::class, 'index']);
        Route::get('restaurant/{partner:id}', [MobileHomeController::class, 'restaurant']);
        Route::post('account/login', [AccessController::class, 'login']);
        Route::post('account/google', [AccessController::class, 'google']);
        Route::post('account/register', [AccessController::class, 'registerFromMobile'])->middleware('throttle:10,1');
        Route::post('login/submit', [AccessController::class, 'login']);

        // Password recovery (emailed code) and phone sign-in (SMS code).
        // Sending is limited harder than verifying to cap email/SMS costs; on
        // top of this per-IP limit, each destination has its own hourly/daily
        // cap and SMS has a global daily budget (config/services.php).
        Route::middleware('throttle:6,10')->group(function () {
            Route::post('account/password/forgot', [AccountRecoveryController::class, 'forgotPassword']);
            Route::post('account/phone/otp', [AccountRecoveryController::class, 'sendPhoneCode']);
            Route::post('account/register/otp', [AccountRecoveryController::class, 'sendRegistrationCode']);
        });
        Route::middleware('throttle:20,10')->group(function () {
            Route::post('account/password/verify', [AccountRecoveryController::class, 'verifyPasswordCode']);
            Route::post('account/password/reset', [AccountRecoveryController::class, 'resetPassword']);
            Route::post('account/phone/login', [AccountRecoveryController::class, 'phoneLogin']);
            Route::post('account/register/verify', [AccountRecoveryController::class, 'verifyRegistrationCode']);
        });

        Route::group(['middleware' => ['auth:api']], function () {
            //
            Route::post('account/logout', [AccessController::class, 'postLogout']);
            Route::get('account/summary', AccountSummaryController::class);
            Route::post('restaurant/review/submit', [RestaurantReviewController::class, 'store']);
            Route::post('user/coordinates', [ResourcesController::class, 'updateUserCoordinates']);
            Route::get('favorites', [FavoriteController::class, 'index']);
            Route::post('favorites/submit', [FavoriteController::class, 'store']);

            Route::post('item/add-cart', [MobileCartController::class, 'addCart']);
            Route::post('item/{status?}/add-cart', [MobileCartController::class, 'addCart']);
            Route::post('cart/{cartItem}/action/{status?}/submit', [MobileCartController::class, 'modifyCartItem']);

            Route::post('checkout/submit', [MobileCheckoutController::class, 'process']);
            Route::post('checkout/order-option/update/submit', [MobileCheckoutController::class, 'updateOrderOption']);
            Route::post('shopping-cart', [MobileCartController::class, 'getCart']);
            Route::get('checkout', [MobileCheckoutController::class, 'checkout']);

            Route::post('checkout/sms/submit', [MobileCheckoutController::class, 'smsSending']);
            Route::post('checkout/sms/confirm/submit', [MobileCheckoutController::class, 'validatedSMScode']);
            Route::post('checkout/update/user/submit', [MobileCheckoutController::class, 'updateUserProfile']);
            Route::post('user/reset/session', [MobileCheckoutController::class, 'resetSession']);

            Route::post('order/{order}', [MobileOrderController::class, 'index']);
            Route::get('getorders', [MobileOrderController::class, 'orders']);
            Route::get('getorder/{order}', [MobileOrderController::class, 'getOrderById']);
            Route::get('rewards', [RewardController::class, 'index']);

            Route::post('address/add/submit', [MobileCheckoutController::class, 'addAddress']);
            Route::get('address/list', [MobileUserController::class, 'getAddresses']);
            Route::post('address/delete/submit', [MobileUserController::class, 'deleteAddress']);
            Route::post('address/submit', [MobileUserController::class, 'addAddress']);
            Route::post('address/status/update/submit', [MobileUserController::class, 'updateAddressStatus']);

            Route::post('/byplaceId', [DistanceController::class, 'getByPlaceId']);
            Route::post('data/dashboard/update/{order}/status/submit', [AdminOrderController::class, 'updateOrderStatus']);
            Route::post('cancel/order/{order}/submit', [MobileOrderController::class, 'updateOrderStatus']);
            Route::post('token/submit', [RiderOrderController::class, 'saveTokenDeviceFood']);

            // Booking
            Route::post('bookings', [MobileBookingController::class, 'index']);
            Route::post('booking/addresses', [MobileBookingController::class, 'getUserAddresses']);
            Route::post('booking/submit', [MobileBookingController::class, 'store']);
            Route::post('booking/address/submit', [MobileBookingAddressesController::class, 'insertNewAddress']);
            Route::post('booking/address/update/submit', [MobileBookingAddressesController::class, 'updateAddress']);
            Route::post('/booking/check', [MobileBookingController::class, 'getKilometerByCoodinates']);
            Route::post('cancel/booking/{booking}/submit', [MobileBookingController::class, 'cancelBooking']);
            Route::post('getbooking/{booking}', [MobileBookingController::class, 'getBookingById']);

            Route::post('booking/address/delete/submit', [MobileBookingController::class, 'deleteBookingAddress']);

            Route::post('checkout/coupon/submit', [MobileCheckoutController::class, 'couponCode']);
            Route::get('checkout/coupons', [MobileCheckoutController::class, 'availableCoupons']);

        });

        Route::post('account/registration/mobile/submit', [AccessController::class, 'registerMobile2'])->middleware('throttle:10,1');
        Route::post('restaurants/sector/{sector}', [MobileHomeController::class, 'listSector']);
        Route::post('restaurants/highlights/{highlights}', [MobileHomeController::class, 'list']);
        Route::post('checkout/address/cart/update/submit', [MobileCheckoutController::class, 'updateAddress']);
    });
});
