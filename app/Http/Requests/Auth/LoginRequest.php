<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /** Maximum failed login attempts per key (mirrors the web login's 5 attempts). */
    public const MAX_ATTEMPTS = 5;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->only('username', 'password');
        
        if (! Auth::attempt($credentials, $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->accountThrottleKey());

            throw ValidationException::withMessages([
                'username' => trans('auth.failed'),
            ]);
        }

        // Check if user is active
        $user = Auth::user();
        if (!$user->is_active) {
            Auth::logout();
            $this->session()->invalidate();
            $this->session()->regenerateToken();

            throw ValidationException::withMessages([
                'username' => 'Account deactivated. Please contact your supervisor.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->accountThrottleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * Two keys are checked: the per-account+IP key (throttleKey) and the
     * per-account key (accountThrottleKey). Five failed attempts on either key
     * lock the login for 60 seconds, mirroring the web login's 5-attempt limiter
     * while making brute force against one account ineffective even from
     * rotating IP addresses (the pre-Funnel API login only had the group
     * throttle:120,1 per IP on top of the per-account+IP limiter).
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $limitedKeys = array_values(array_filter(
            [$this->throttleKey(), $this->accountThrottleKey()],
            fn (string $key) => RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS),
        ));

        if ($limitedKeys === []) {
            return;
        }

        event(new Lockout($this));

        $seconds = max(array_map(
            fn (string $key) => RateLimiter::availableIn($key),
            $limitedKeys,
        ));

        throw ValidationException::withMessages([
            'username' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('username')).'|'.$this->ip());
    }

    /**
     * Per-account throttle key: failed attempts for one account are counted
     * across IPs, so rotating addresses cannot brute-force a single username.
     */
    public function accountThrottleKey(): string
    {
        return 'login-account|'.Str::transliterate(Str::lower($this->string('username')));
    }
}
