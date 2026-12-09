<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Mail\CustomerVerificationCodeMail;
use App\Model\Cart;
use App\Services\CustomerOtpService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Customer app: password recovery by emailed code, and sign-in with an SMS
 * code sent to the account's mobile number.
 *
 * Send-code endpoints answer the same way whether or not an account exists,
 * so they cannot be used to discover registered emails or numbers. For an
 * unknown account nothing is sent and the challenge never accepts a code.
 */
class AccountRecoveryController extends Controller
{
    public function __construct(private CustomerOtpService $otp) {}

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
        if ($wait = $this->otp->secondsUntilResend('recovery', $email)) {
            return $this->error("Please wait {$wait} seconds before requesting another code.", 429);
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
            'verification_token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:6|max:72|confirmed',
        ]);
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

        if (! $user || Str::lower($user->email) !== $email) {
            return $this->error('This reset link has expired. Please start again.', 422);
        }

        DB::transaction(function () use ($user, $challenge) {
            // Clearing api_token signs the account out of every device.
            $user->forceFill([
                'password' => Hash::make(request('password')),
                'api_token' => null,
            ])->save();

            DB::table(CustomerOtpService::TABLE)
                ->where('purpose', 'recovery')
                ->where('destination', $challenge->destination)
                ->delete();
        });

        return response()->json([
            'status' => 1,
            'message' => 'Your password has been reset. You can now log in.',
        ]);
    }

    /** POST /api/mobile/account/phone/otp  { mobile } */
    public function sendPhoneCode(Request $request): JsonResponse
    {
        $mobile = CustomerOtpService::normalizePhilippineMobile($request->input('mobile'));
        if (! $mobile) {
            return $this->error('Enter a valid Philippine mobile number.', 422);
        }

        if (! config('services.semaphore.key')) {
            return $this->error('Phone sign-in is not available right now.', 503);
        }

        if ($wait = $this->otp->secondsUntilResend('login', $mobile)) {
            return $this->error("Please wait {$wait} seconds before requesting another code.", 429);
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

        if ($user) {
            try {
                Http::asForm()
                    ->timeout(10)
                    ->post(config('services.semaphore.url'), [
                        'apikey' => config('services.semaphore.key'),
                        'number' => $mobile,
                        'message' => "Your PahatudFood login code is {$code}. It expires in 10 minutes. Never share this code.",
                        'sendername' => config('services.semaphore.sender'),
                    ])
                    ->throw();
            } catch (Throwable $exception) {
                $this->otp->discard($reference);
                report($exception);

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
        if (! $user) {
            return $this->error('This account is no longer available.', 422);
        }

        // Same session/token handling as AccessController::login and ::google.
        $apiToken = uniqid(base64_encode(Str::random(60)));
        $user->forceFill([
            'api_token' => $apiToken,
            'ip_address' => $request->ip(),
        ])->save();

        Auth::login($user);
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
