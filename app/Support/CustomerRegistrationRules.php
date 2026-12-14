<?php

namespace App\Support;

use App\Services\CustomerOtpService;
use App\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Validation shared by every customer sign-up path (web form, web API and
 * the mobile app), so an account made one way is as strict as any other.
 *
 * - Email: a real address, unique without regard to case.
 * - Mobile: a valid Philippine mobile number, unique in whatever format it
 *   was stored. One number per account keeps SMS login unambiguous.
 * - Password: 8–72 characters with letters and numbers (bcrypt reads at most
 *   72 bytes, so anything longer would be silently truncated).
 */
class CustomerRegistrationRules
{
    public static function password(): array
    {
        return ['required', 'string', 'max:72', Password::min(8)->letters()->numbers()];
    }

    public static function name(): array
    {
        return ['required', 'string', 'max:75', "regex:/^[\\pL\\pM][\\pL\\pM .'-]*$/u"];
    }

    public static function email(): array
    {
        return [
            'required', 'string', 'email:rfc', 'max:255',
            function (string $attribute, mixed $value, Closure $fail) {
                if (User::whereRaw('LOWER(email) = ?', [Str::lower(trim((string) $value))])->exists()) {
                    $fail('This email is already registered. Log in or reset your password instead.');
                }
            },
        ];
    }

    public static function mobile(): array
    {
        return [
            'required', 'string', 'max:30',
            function (string $attribute, mixed $value, Closure $fail) {
                $mobile = CustomerOtpService::normalizePhilippineMobile((string) $value);
                if (! $mobile) {
                    $fail('Enter a valid Philippine mobile number, like 09171234567.');
                } elseif (self::mobileTaken($mobile)) {
                    $fail('This mobile number is already registered to another account.');
                }
            },
        ];
    }

    public static function messages(): array
    {
        return [
            'password.min' => 'Your password must be at least 8 characters.',
            'password.max' => 'Your password must be at most 72 characters.',
            'password.confirmed' => 'The passwords do not match.',
            'regex' => 'The :attribute may only contain letters, spaces, apostrophes, dots and dashes.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => 'This email is already registered. Log in or reset your password instead.',
        ];
    }

    /** The form values are stored in: trimmed names, lower-case email, 09XXXXXXXXX. */
    public static function normalized(array $data): array
    {
        foreach (['firstname', 'lastname', 'fullname'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::squish($data[$field]);
            }
        }
        if (isset($data['email'])) {
            $data['email'] = Str::lower(trim($data['email']));
        }
        if (isset($data['mobile'])) {
            $data['mobile'] = CustomerOtpService::normalizePhilippineMobile($data['mobile']) ?? $data['mobile'];
        }

        return $data;
    }

    private static function mobileTaken(string $mobile): bool
    {
        return User::query()
            ->whereIn(
                DB::raw("REPLACE(REPLACE(mobile, ' ', ''), '-', '')"),
                CustomerOtpService::mobileVariants($mobile),
            )
            ->exists();
    }
}
