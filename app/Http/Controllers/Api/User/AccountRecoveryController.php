<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Mail\CustomerVerificationCodeMail;
use App\Model\Cart;
use App\Services\CustomerOtpService;
use App\Services\SemaphoreSms;
use App\Services\SmsDeliveryException;
use App\Support\CustomerRegistrationRules;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Customer app: SMS verification for registration and sign-in, and email
 * verification for password recovery.
 *
 * Recovery and sign-in requests answer the same way whether or not an account exists,
 * so they cannot be used to discover registered emails or numbers. For an
 * unknown account nothing is sent and the challenge never accepts a code.
 */
class AccountRecoveryController extends Controller
{
    private const LOGIN_SMS = 'Your PahatudFood login code is {otp}. It expires in 10 minutes. Never share it with anyone, including Pahatud staff.';

    private const REGISTRATION_SMS = 'Your PahatudFood registration code is {otp}. It expires in 10 minutes. Never share it with anyone, including Pahatud staff.';

    private const PASSWORD_CHANGED_SMS = 'Your PahatudFood password was just changed and other devices were signed out. If this was not you, contact Pahatud support right away.';

    public function __construct(
        private CustomerOtpService $otp,
        private SemaphoreSms $sms,
    ) {}

    public function sendRegistrationCode(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['mobile' => CustomerRegistrationRules::mobile()]);
        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $mobile = CustomerOtpService::normalizePhilippineMobile($request->input('mobile'));
        $purpose = CustomerOtpService::REGISTRATION;

        // Create the challenge under the lock so parallel requests share the cooldown.
        $challenge = Cache::lock('registration-otp:'.hash('sha256', $mobile), 10)->get(function () use ($mobile, $purpose) {
            if (! $this->sms->isOtpAvailable()) {
                return $this->error('SMS codes are not available right now. Please try again later.', 503);
            }
            if ($response = $this->throttled($purpose, $mobile)) {
                return $response;
            }

            return $this->otp->issue($purpose, 'sms', $mobile, null);
        });

        if ($challenge instanceof JsonResponse) {
            return $challenge;
        }
        if ($challenge === false) {
            return $this->error('A code request is already in progress. Please try again shortly.', 429);
        }

        [$reference, $code] = $challenge;
        try {
            $delivered = $this->sms->sendOtp($mobile, self::REGISTRATION_SMS, $code);
            if ($delivered !== $code) {
                $this->otp->replaceCode($reference, $delivered);
            }
        } catch (SmsDeliveryException $exception) {
            $this->otp->discard($reference);
            report($exception);

            return $this->error('We couldn\'t send the SMS right now. Please try again.', 503);
        }

        return $this->challengeResponse($reference);
    }

    public function verifyRegistrationCode(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge_id' => 'required|uuid',
            'code' => 'required|digits:6',
        ]);
        if ($validator->fails()) {
            return $this->error('Enter the 6-digit code.', 422, $validator->errors()->toArray());
        }

        return DB::transaction(function () use ($request) {
            $result = $this->otp->check(
                $request->input('challenge_id'),
                CustomerOtpService::REGISTRATION,
                $request->input('code'),
            );
            if (is_array($result)) {
                return $this->error($result[1], $result[0]);
            }

            return response()->json([
                'status' => 1,
                'message' => 'Code confirmed.',
                'verification_token' => $this->otp->markVerified($result),
                'expires_in_seconds' => CustomerOtpService::REGISTRATION_WINDOW_SECONDS,
            ]);
        });
    }

    /** POST /api/mobile/account/password/forgot  { email } */
    public function forgotPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|max:255',
        ]);
        if ($validator->fails()) {
            return $this->error('Enter a valid email address.', 422, $validator->errors()->toArray());
        }

        $email = Str::lower(trim($request->input('email')));
        if ($response = $this->throttled('recovery', $email)) {
            return $response;
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        [$reference, $code] = $this->otp->issue('recovery', 'email', $email, $user?->id);

        if ($user) {
            try {
                Mail::to($user->email)->send(new CustomerVerificationCodeMail($code));
            } catch (Throwable $exception) {
                $this->otp->discard($reference);
                report($exception);

                return $this->error('We couldn\'t send the email right now. Please try again.', 503);
            }
        }

        return $this->challengeResponse($reference);
    }

    /** POST /api/mobile/account/password/verify  { challenge_id, code } */
    public function verifyPasswordCode(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge_id' => 'required|uuid',
            'code' => 'required|digits:6',
        ]);
        if ($validator->fails()) {
            return $this->error('Enter the 6-digit code.', 422, $validator->errors()->toArray());
        }

        $result = $this->otp->check($request->input('challenge_id'), 'recovery', $request->input('code'));
        if (is_array($result)) {
            return $this->error($result[1], $result[0]);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Code confirmed.',
            'verification_token' => $this->otp->markVerified($result),
        ]);
    }

    /**
     * POST /api/mobile/account/password/reset
     * { challenge_id, verification_token, email, password, password_confirmation }
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge_id' => 'required|uuid',
            'verification_token' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => array_merge(CustomerRegistrationRules::password(), ['confirmed']),
        ], CustomerRegistrationRules::messages());
        if ($validator->fails()) {
            $message = $validator->errors()->first('password')
                ?: 'Please check the details and try again.';

            return $this->error($message, 422, $validator->errors()->toArray());
        }

        $email = Str::lower(trim($request->input('email')));
        $challenge = $this->otp->findAuthorizedReset(
            $request->input('challenge_id'),
            $request->input('verification_token'),
            $email,
        );
        $user = $challenge ? User::find($challenge->user_id) : null;

        // The account must still own the email the code went to.
        if (! $user || Str::lower((string) $user->email) !== $email) {
            return $this->error('This reset link has expired. Please start again.', 422);
        }

        if (Hash::check($request->input('password'), (string) $user->password)) {
            return $this->error('Choose a password you have not used for this account.', 422);
        }

        DB::transaction(function () use ($user, $challenge, $request) {
            // Clearing api_token signs the app out on every device; a new
            // remember_token kills every "remember me" cookie on the web.
            $user->forceFill([
                'password' => Hash::make($request->input('password')),
                'api_token' => null,
                'remember_token' => Str::random(60),
            ])->save();

            DB::table(CustomerOtpService::TABLE)
                ->where('purpose', 'recovery')
                ->where('destination', $challenge->destination)
                ->delete();
        });

        Log::notice('customer.password_reset', ['user_id' => $user->id, 'ip' => $request->ip()]);
        $this->notifyPasswordChanged($user);

        return response()->json([
            'status' => 1,
            'message' => 'Your password has been reset. You can now log in.',
        ]);
    }

    /**
     * POST /api/mobile/account/phone/otp  { mobile }
     *
     * The order of checks matters: everything that can refuse a request runs
     * before the account lookup, so refusals never reveal whether the number
     * is registered.
     */
    public function sendPhoneCode(Request $request): JsonResponse
    {
        $mobile = CustomerOtpService::normalizePhilippineMobile($request->input('mobile'));
        if (! $mobile) {
            return $this->error('Enter a valid Philippine mobile number.', 422);
        }

        if (! $this->sms->isOtpAvailable()) {
            return $this->error('SMS codes are not available right now. Please try again later.', 503);
        }

        if ($response = $this->throttled('login', $mobile)) {
            return $response;
        }

        $users = $this->usersWithMobile($mobile);
        if ($users->count() > 1) {
            return $this->error(
                'More than one account uses this number. Please log in with your email.',
                409,
            );
        }
        $user = $users->first();

        [$reference, $code] = $this->otp->issue('login', 'sms', $mobile, $user?->id);

        \Log::info('customer.sms_login', [
            'mobile' => $mobile,
            'user_id' => $user?->id,
            'challenge_id' => $reference,
            'code' => $code,
        ]);

        if ($user) {
            try {
                $delivered = $this->sms->sendOtp($mobile, self::LOGIN_SMS, $code);
                \Log::info('customer.sms_login.delivered', [
                    'mobile' => $mobile,
                    'user_id' => $user->id,
                    'challenge_id' => $reference,
                    'code' => $delivered,
                ]);
                if ($delivered !== $code) {
                    $this->otp->replaceCode($reference, $delivered);
                }
            } catch (SmsDeliveryException $exception) {
                $this->otp->discard($reference);
                report($exception);

                \Log::critical('customer.sms_login.failed', [
                    'mobile' => $mobile,
                    'user_id' => $user->id,
                    'challenge_id' => $reference,
                    'exception' => $exception->getMessage(),
                ]);
                return $this->error('We couldn\'t send the SMS right now. Please try again.', 503);
            }
        }

        return $this->challengeResponse($reference);
    }

    /** POST /api/mobile/account/phone/login  { challenge_id, mobile, code } */
    public function phoneLogin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'challenge_id' => 'required|uuid',
            'mobile' => 'required|string',
            'code' => 'required|digits:6',
        ]);
        $mobile = CustomerOtpService::normalizePhilippineMobile($request->input('mobile'));
        if ($validator->fails() || ! $mobile) {
            return $this->error('Enter the 6-digit code.', 422, $validator->errors()->toArray());
        }

        $result = $this->otp->check($request->input('challenge_id'), 'login', $request->input('code'));
        if (is_array($result)) {
            return $this->error($result[1], $result[0]);
        }
        if ($result->destination !== $mobile) {
            return $this->error('This code is invalid or has expired. Request a new one.', 422);
        }

        $user = User::find($result->user_id);
        $this->otp->discard($result->reference);
        if (! $user || CustomerOtpService::normalizePhilippineMobile($user->mobile) !== $mobile) {
            return $this->error('This account is no longer available.', 422);
        }

        // Same session/token handling as AccessController::login and ::google.
        $apiToken = uniqid(base64_encode(Str::random(60)));
        $user->forceFill([
            'api_token' => $apiToken,
            'ip_address' => $request->ip(),
        ])->save();

        Auth::login($user);
        Log::notice('customer.sms_login', ['user_id' => $user->id, 'ip' => $request->ip()]);
        $sessionId = Session::getId();
        $cart = Cart::firstOrCreate([
            'session_id' => $sessionId,
            'ip_address' => $request->ip(),
        ]);
        $cart->user_id = $user->id;
        $cart->save();

        return response()->json([
            'status' => 1,
            'name' => trim($user->firstname.' '.$user->lastname),
            'firstname' => $user->firstname,
            'lastname' => $user->lastname,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'currency' => 'PHP',
            'access_token' => $apiToken,
            'session_id' => $sessionId,
            'photo' => $user->avatar,
        ]);
    }

    /** Resend cooldown, then the per-destination hourly/daily caps. */
    private function throttled(string $purpose, string $destination): ?JsonResponse
    {
        if ($wait = $this->otp->secondsUntilResend($purpose, $destination)) {
            return $this->error("Please wait {$wait} seconds before requesting another code.", 429);
        }

        if ($wait = $this->otp->hitDestinationLimit($destination)) {
            $minutes = (int) ceil($wait / 60);

            return $this->error("Too many codes requested. Please try again in {$minutes} minutes.", 429);
        }

        return null;
    }

    /** Best effort: a failed notice must not undo a completed reset. */
    private function notifyPasswordChanged(User $user): void
    {
        $mobile = CustomerOtpService::normalizePhilippineMobile($user->mobile);
        if (! $mobile || ! $this->sms->isAvailable()) {
            return;
        }

        try {
            $this->sms->send($mobile, self::PASSWORD_CHANGED_SMS);
        } catch (SmsDeliveryException $exception) {
            report($exception);
        }
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function usersWithMobile(string $mobile)
    {
        return User::query()
            ->whereIn(
                DB::raw("REPLACE(REPLACE(mobile, ' ', ''), '-', '')"),
                CustomerOtpService::mobileVariants($mobile),
            )
            ->limit(2)
            ->get();
    }

    private function challengeResponse(string $reference): JsonResponse
    {
        return response()->json([
            'status' => 1,
            'message' => 'Verification code sent.',
            'challenge_id' => $reference,
            'expires_in_seconds' => CustomerOtpService::EXPIRES_IN_SECONDS,
            'resend_after_seconds' => CustomerOtpService::RESEND_AFTER_SECONDS,
        ], 202);
    }

    private function error(string $message, int $status, array $errors = []): JsonResponse
    {
        return response()->json(array_filter([
            'status' => 0,
            'message' => $message,
            'errors' => $errors ?: null,
        ], fn ($value) => $value !== null), $status);
    }
}
