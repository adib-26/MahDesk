<?php

namespace App\Http\Requests\Auth;

use App\Auth\PasswordVerifier;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): User
    {
        $this->ensureIsNotRateLimited();

        $user = app(PasswordVerifier::class)->verify(
            $this->string('email')->toString(),
            $this->string('password')->toString(),
        );

        if ($user === null) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->accountKey(), 900);
            app(AuditLogger::class)->record('auth.login_failed', null, null, null, [
                'email' => Str::lower($this->string('email')->toString()),
            ]);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        $limited = RateLimiter::tooManyAttempts($this->throttleKey(), 5)
            || RateLimiter::tooManyAttempts($this->accountKey(), 10);

        if (! $limited) {
            return;
        }

        event(new Lockout($this));

        $seconds = max(
            RateLimiter::availableIn($this->throttleKey()),
            RateLimiter::availableIn($this->accountKey()),
        );

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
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
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }

    /** Caps guesses of one account no matter how many addresses they come from. */
    public function accountKey(): string
    {
        return 'login-account|'.Str::transliterate(Str::lower($this->string('email')));
    }
}
