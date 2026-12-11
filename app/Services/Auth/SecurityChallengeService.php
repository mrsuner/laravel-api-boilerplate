<?php

namespace App\Services\Auth;

use App\Enums\SecurityPurpose;
use App\Exceptions\AccountSecurityException;
use App\Jobs\SendSecurityCode;
use App\Models\Otp;
use App\Models\User;
use App\Services\Otp\DatabaseDriver;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class SecurityChallengeService
{
    public function __construct(private readonly AccountSecurity $security) {}

    public function issue(User $snapshot, string $context, SecurityPurpose $purpose, ?string $target): array
    {
        abort_unless(config('boilerplate.auth.security.otp_enabled', true), 404);

        return $this->security->locked($snapshot, function (User $user) use ($context, $purpose, $target): array {
            $this->security->assertPublicMutation($user);
            if (! $user->hasVerifiedEmail()) {
                throw new AccountSecurityException('email_unverified', 'Verify your email before requesting a security challenge.', 403);
            }
            $key = 'security:issue:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, (int) config('boilerplate.auth.security.issue_max', 3))) {
                throw new AccountSecurityException('security_rate_limited', 'Too many security requests.', 429);
            }
            RateLimiter::hit($key, 600);
            $identifier = hash('sha256', $user->id.'|'.$context.'|'.$purpose->value.'|'.$target);
            Otp::query()->where('identifier', $identifier)->where('purpose', $purpose->value)->delete();
            $code = (string) random_int(100000, 999999);
            $challenge = Otp::create([
                'identifier' => $identifier, 'purpose' => $purpose->value, 'user_id' => $user->id,
                'context_hash' => $context, 'target' => $target, 'auth_version' => $user->auth_version,
                'token' => DatabaseDriver::digest($identifier, $code),
                'expires_at' => now()->addMinutes((int) config('boilerplate.auth.security.challenge_minutes', 10)),
            ]);
            SendSecurityCode::dispatch($challenge->id, $code)->afterCommit();

            return ['challenge_id' => $challenge->id, 'expires_at' => $challenge->expires_at->toIso8601String()];
        });
    }

    /** Return a failure so the caller commits failed-attempt counters before reporting it. */
    public function verify(User $user, string $context, SecurityPurpose $purpose, ?string $target, array $input): ?AccountSecurityException
    {
        $this->security->assertPublicMutation($user);
        $key = 'security:verify:'.$user->id;
        $max = (int) config('boilerplate.auth.security.verify_max', 10);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return new AccountSecurityException('security_rate_limited', 'Too many security attempts.', 429);
        }
        RateLimiter::hit($key, 600);
        if (isset($input['current_password'])) {
            $valid = config('boilerplate.auth.password_auth_enabled', true) && $user->password
                && Hash::check($input['current_password'], $user->password);

            return $valid ? null : new AccountSecurityException('invalid_security_credentials', 'The current password is incorrect.');
        }
        if (! config('boilerplate.auth.security.otp_enabled', true)) {
            return new AccountSecurityException('security_otp_disabled', 'Security email verification is disabled.', 404);
        }
        $challenge = Otp::query()->whereKey($input['challenge_id'] ?? '')
            ->where('user_id', $user->id)->where('purpose', $purpose->value)->lockForUpdate()->first();
        if (! $challenge || $challenge->context_hash !== $context || $challenge->target !== $target
            || (int) $challenge->auth_version !== (int) $user->auth_version || $challenge->expires_at->lessThanOrEqualTo(now())
            || $challenge->consumed_at || $challenge->attempts >= (int) config('boilerplate.auth.security.challenge_attempts', 5)) {
            return new AccountSecurityException('invalid_security_credentials', 'Invalid or expired security challenge.');
        }
        $challenge->increment('attempts');
        if (! hash_equals($challenge->token, DatabaseDriver::digest($challenge->identifier, $input['challenge_code'] ?? ''))) {
            return new AccountSecurityException('invalid_security_credentials', 'Invalid or expired security challenge.');
        }
        $challenge->update(['consumed_at' => now()]);

        return null;
    }

    public function issueLinkState(User $user, string $context, string $provider): string
    {
        $state = Str::random(64);
        Otp::create([
            'identifier' => hash('sha256', $state), 'purpose' => 'social_link_state',
            'token' => hash('sha256', $state), 'user_id' => $user->id,
            'context_hash' => $context, 'target' => $provider, 'auth_version' => $user->auth_version,
            'expires_at' => now()->addMinutes(10),
        ]);

        return $state;
    }

    public function consumeLinkState(User $snapshot, string $context, string $provider, string $state): User
    {
        return $this->security->locked($snapshot, function (User $user) use ($context, $provider, $state): User {
            $this->security->assertPublicMutation($user);
            $deleted = Otp::query()->where('purpose', 'social_link_state')->where('identifier', hash('sha256', $state))
                ->where('user_id', $user->id)->where('context_hash', $context)->where('target', $provider)
                ->where('auth_version', $user->auth_version)->where('expires_at', '>', now())->delete();
            if ($deleted !== 1) {
                throw new AccountSecurityException('invalid_social_state', 'Invalid social authentication state.');
            }

            return $user;
        });
    }
}
