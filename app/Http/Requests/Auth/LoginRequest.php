<?php

namespace App\Http\Requests\Auth;

use App\Tenancy\TenantContext;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Whether the caller may make this request at all.
     *
     * Open by definition: this is the request made by someone who has no session yet.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $this->ensureBelongsHere();

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * The central domain is the platform staff area; tenant staff sign in on
     * their own subdomain. Only the first check is load-bearing — a tenant's
     * subdomain already can't authenticate anyone else, because TenantScope
     * hides them from the user lookup — but stating both keeps the rule in
     * one readable place.
     *
     * Deliberately fails with the same message as bad credentials, so this
     * can't be used to discover that an address has an account elsewhere.
     */
    protected function ensureBelongsHere(): void
    {
        $tenant = app(TenantContext::class);
        $user = Auth::user();

        $misplaced = $tenant->check()
            ? $user->tenant_id !== $tenant->id()
            : ! $user->isPlatformAdmin();

        // A deactivated account fails the same way, and for the same reason:
        // saying "your account is deactivated" would confirm the address
        // exists to anyone guessing.
        if (! $misplaced && $user->isActive()) {
            return;
        }

        Auth::guard('web')->logout();
        RateLimiter::hit($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.failed'),
        ]);
    }

    /**
     * Ensure the login request is not rate limited.
     */
    protected function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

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
    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
