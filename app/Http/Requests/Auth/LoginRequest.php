<?php

namespace App\Http\Requests\Auth;

use App\Models\AuditLog;
use App\Services\LoginCaptcha;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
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
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'captcha' => config('auth.login_captcha', true)
                ? ['required', 'string', 'max:10']
                : ['nullable', 'string', 'max:10'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials (email or employee number + captcha).
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $identifier = trim($this->string('email')->toString());

        if (config('auth.login_captcha', true) && ! LoginCaptcha::verifyAndConsume($this->string('captcha')->toString())) {
            $this->recordFailedAttempt();
            AuditLog::create([
                'user_id' => null,
                'action' => 'user_login_failed',
                'entity_type' => 'User',
                'entity_id' => null,
                'metadata' => ['identifier' => Str::limit($identifier, 120, ''), 'reason' => 'invalid_captcha'],
                'ip_address' => $this->ip(),
            ]);

            throw ValidationException::withMessages([
                'captcha' => 'Invalid or expired captcha. Please try again.',
            ]);
        }

        $credentials = filter_var($identifier, FILTER_VALIDATE_EMAIL)
            ? ['email' => Str::lower($identifier), 'password' => $this->string('password')->toString(), 'is_active' => true]
            : ['employee_no' => $identifier, 'password' => $this->string('password')->toString(), 'is_active' => true];

        if (! Auth::attempt($credentials, $this->boolean('remember'))) {
            $this->recordFailedAttempt();
            AuditLog::create([
                'user_id' => null,
                'action' => 'user_login_failed',
                'entity_type' => 'User',
                'entity_id' => null,
                'metadata' => ['identifier' => Str::limit($identifier, 120, ''), 'reason' => 'invalid_credentials'],
                'ip_address' => $this->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->strikeKey());
    }

    /**
     * Record a failed login attempt on both account+IP and IP-wide spray limiters.
     * Escalates account+IP lockout duration after repeated lockouts within an hour.
     */
    public function recordFailedAttempt(): void
    {
        $key = $this->throttleKey();
        $strikeKey = $this->strikeKey();
        $strikes = (int) RateLimiter::attempts($strikeKey);
        $decaySeconds = $strikes >= 2 ? 900 : ($strikes >= 1 ? 300 : 60);

        RateLimiter::hit($key, $decaySeconds);
        RateLimiter::hit($this->ipThrottleKey(), 300);

        if (RateLimiter::attempts($key) === 5) {
            RateLimiter::hit($strikeKey, 3600);
        }
    }

    /**
     * Ensure the login request is not rate limited by account+IP or IP-wide spray limits.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (RateLimiter::tooManyAttempts($this->ipThrottleKey(), 20)) {
            event(new Lockout($this));
            $seconds = RateLimiter::availableIn($this->ipThrottleKey());
            AuditLog::create([
                'user_id' => null,
                'action' => 'user_login_locked',
                'entity_type' => 'User',
                'entity_id' => null,
                'metadata' => [
                    'scope' => 'ip_spray',
                    'identifier' => Str::limit(trim($this->string('email')->toString()), 120, ''),
                    'seconds' => $seconds,
                ],
                'ip_address' => $this->ip(),
            ]);

            throw ValidationException::withMessages([
                'email' => trans('auth.throttle', [
                    'seconds' => $seconds,
                    'minutes' => ceil($seconds / 60),
                ]),
            ]);
        }

        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());
        AuditLog::create([
            'user_id' => null,
            'action' => 'user_login_locked',
            'entity_type' => 'User',
            'entity_id' => null,
            'metadata' => [
                'scope' => 'account_ip',
                'identifier' => Str::limit(trim($this->string('email')->toString()), 120, ''),
                'seconds' => $seconds,
                'strikes' => (int) RateLimiter::attempts($this->strikeKey()),
            ],
            'ip_address' => $this->ip(),
        ]);

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request (account + IP).
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower(trim($this->string('email')->toString())).'|'.$this->ip());
    }

    public function strikeKey(): string
    {
        return 'login-strikes:'.$this->throttleKey();
    }

    public function ipThrottleKey(): string
    {
        return 'login-ip:'.($this->ip() ?: 'unknown');
    }
}
