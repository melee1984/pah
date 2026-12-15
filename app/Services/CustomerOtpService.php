<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Issues and checks one-time codes for the customer app.
 *
 * Codes are 6 digits, stored as HMAC-SHA-256 hashes keyed with APP_KEY (so a
 * leaked table cannot be brute-forced offline), valid for 10 minutes, and
 * allow at most 5 wrong attempts. A new code for the same purpose and
 * destination can only be requested once the resend cooldown has passed, and
 * each destination has an hourly and daily cap across all purposes.
 */
class CustomerOtpService
{
    public const TABLE = 'customer_otp_challenges';

    public const REGISTRATION = 'registration';

    public const REGISTRATION_WINDOW_SECONDS = 900;

    public const EXPIRES_IN_SECONDS = 600;

    public const RESEND_AFTER_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    /** How long a verified recovery challenge may still be used to reset. */
    public const RESET_WINDOW_SECONDS = 900;

    /**
     * Seconds the caller must still wait before another code may be sent to
     * this destination, or 0 when a new code may be sent now.
     */
    public function secondsUntilResend(string $purpose, string $destination): int
    {
        $latest = DB::table(self::TABLE)
            ->where('purpose', $purpose)
            ->where('destination', $destination)
            ->orderByDesc('id')
            ->value('created_at');

        if (! $latest) {
            return 0;
        }

        $elapsed = Carbon::parse($latest)->diffInSeconds(now(), true);

        return max(0, self::RESEND_AFTER_SECONDS - (int) floor($elapsed));
    }

    /**
     * Seconds until [destination] may be sent another code under the hourly
     * and daily caps, or 0 when it may. Allowed requests are counted at once,
     * before the account lookup, so a capped answer means the same thing for
     * registered and unknown destinations.
     */
    public function hitDestinationLimit(string $destination): int
    {
        $limits = [
            'hour' => [(int) config('services.semaphore.per_destination_hourly', 5), 3600],
            'day' => [(int) config('services.semaphore.per_destination_daily', 10), 86400],
        ];
        $id = hash('sha256', Str::lower($destination));

        foreach ($limits as $window => [$max, $decay]) {
            $key = "otp-destination:{$window}:{$id}";
            if (RateLimiter::tooManyAttempts($key, max(1, $max))) {
                return max(1, RateLimiter::availableIn($key));
            }
        }
        foreach ($limits as $window => [, $decay]) {
            RateLimiter::hit("otp-destination:{$window}:{$id}", $decay);
        }

        return 0;
    }

    /**
     * Creates a challenge and returns [reference, plain code]. Earlier open
     * challenges for the same purpose and destination are discarded so only
     * the newest code works.
     *
     * @return array{0: string, 1: string}
     */
    public function issue(string $purpose, string $channel, string $destination, ?int $userId): array
    {
        $code = (string) random_int(100000, 999999);
        $reference = (string) Str::uuid();

        DB::transaction(function () use ($purpose, $channel, $destination, $userId, $code, $reference) {
            DB::table(self::TABLE)
                ->where('purpose', $purpose)
                ->where('destination', $destination)
                ->whereNull('verified_at')
                ->delete();

            DB::table(self::TABLE)->insert([
                'reference' => $reference,
                'purpose' => $purpose,
                'channel' => $channel,
                'destination' => $destination,
                'user_id' => $userId,
                'code_hash' => self::hashCode($code),
                'expires_at' => now()->addSeconds(self::EXPIRES_IN_SECONDS),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return [$reference, $code];
    }

    /** Stores the code the SMS provider says it actually delivered. */
    public function replaceCode(string $reference, string $code): void
    {
        DB::table(self::TABLE)->where('reference', $reference)->update([
            'code_hash' => self::hashCode($code),
            'updated_at' => now(),
        ]);
    }

    public function discard(string $reference): void
    {
        DB::table(self::TABLE)->where('reference', $reference)->delete();
    }

    /**
     * Checks a code. Returns the challenge row on success, or an
     * [HTTP status, message] pair describing why it was rejected.
     *
     * @return object|array{0: int, 1: string}
     */
    public function check(string $reference, string $purpose, string $code): object|array
    {
        $challenge = DB::table(self::TABLE)
            ->where('reference', $reference)
            ->where('purpose', $purpose)
            ->when($purpose === self::REGISTRATION, fn ($query) => $query->lockForUpdate())
            ->first();

        if (! $challenge || $challenge->verified_at || now()->greaterThan(Carbon::parse($challenge->expires_at))) {
            return [422, 'This code is invalid or has expired. Request a new one.'];
        }

        if ($challenge->attempts >= self::MAX_ATTEMPTS) {
            return [429, 'Too many incorrect attempts. Request a new code.'];
        }

        // A challenge created for an unknown account (to avoid revealing which
        // emails or numbers are registered) never accepts any code.
        if ((! $challenge->user_id && $purpose !== self::REGISTRATION)
            || ! hash_equals($challenge->code_hash, self::hashCode($code))) {
            DB::table(self::TABLE)->where('id', $challenge->id)->increment('attempts');

            return [422, 'The verification code is incorrect.'];
        }

        return $challenge;
    }

    /** Marks a checked challenge verified and returns its one-time token. */
    public function markVerified(object $challenge): string
    {
        $token = Str::random(80);

        DB::table(self::TABLE)->where('id', $challenge->id)->update([
            'verification_token_hash' => hash('sha256', $token),
            'verified_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    /** Call inside the account creation transaction so failures restore the proof. */
    public function consumeRegistrationVerification(string $reference, string $token, string $mobile): bool
    {
        $challenge = DB::table(self::TABLE)
            ->where('purpose', self::REGISTRATION)
            ->where('destination', $mobile)
            ->whereNotNull('verified_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->firstWhere('reference', $reference);

        if (! $challenge
            || ! hash_equals((string) $challenge->verification_token_hash, hash('sha256', $token))
            || Carbon::parse($challenge->verified_at)->addSeconds(self::REGISTRATION_WINDOW_SECONDS)->isPast()) {
            return false;
        }

        $this->discard($challenge->reference);

        return true;
    }

    /**
     * Returns the verified recovery challenge that [token] authorizes for
     * [destination] (the email or normalized mobile the code went to), if any.
     */
    public function findAuthorizedReset(string $reference, string $token, string $destination): ?object
    {
        $challenge = DB::table(self::TABLE)
            ->where('reference', $reference)
            ->where('purpose', 'recovery')
            ->where('destination', $destination)
            ->whereNotNull('verified_at')
            ->whereNotNull('user_id')
            ->first();

        if (
            ! $challenge
            || ! $challenge->verification_token_hash
            || ! hash_equals($challenge->verification_token_hash, hash('sha256', $token))
            || Carbon::parse($challenge->verified_at)->addSeconds(self::RESET_WINDOW_SECONDS)->isPast()
        ) {
            return null;
        }

        return $challenge;
    }

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * Normalizes a Philippine mobile number to 09XXXXXXXXX, accepting +63,
     * 63, 09 and 9 prefixes with spaces or dashes. Returns null if invalid.
     */
    public static function normalizePhilippineMobile(?string $input): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $input);

        if (str_starts_with($digits, '63')) {
            $digits = '0'.substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * Every format the same number may have been stored in, because
     * registration saves the mobile number exactly as the customer typed it.
     *
     * @return list<string>
     */
    public static function mobileVariants(string $localMobile): array
    {
        $national = substr($localMobile, 1); // 9XXXXXXXXX

        return [$localMobile, '+63'.$national, '63'.$national, $national];
    }
}
