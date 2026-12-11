<?php

namespace App\Services\Auth;

use App\Exceptions\AccountSecurityException;
use App\Models\Otp;
use App\Models\User;
use App\Services\Otp\Contracts\OtpService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountSecurity
{
    public function locked(User $snapshot, Closure $operation): mixed
    {
        $result = DB::transaction(function () use ($snapshot, $operation): mixed {
            $user = User::query()->lockForUpdate()->findOrFail($snapshot->id);
            $this->assertCurrent($user, (int) $snapshot->auth_version);

            return $operation($user);
        });
        if ($result instanceof AccountSecurityException) {
            throw $result;
        }

        return $result;
    }

    public function assertCurrent(User $user, int $version): void
    {
        if (! $user->is_active) {
            throw new AccountSecurityException('account_inactive', 'Account is inactive.', 403);
        }
        if ((int) $user->auth_version !== $version) {
            throw new AuthenticationException('Authentication has been revoked.');
        }
    }

    public function isInternal(User $user): bool
    {
        $roles = (array) config('boilerplate.auth.security.protected_roles', ['admin']);
        $permissions = (array) config('boilerplate.auth.security.protected_permissions', []);

        return $user->roles()->whereIn('name', $roles)->exists()
            || $user->permissions()->whereIn('name', $permissions)->exists()
            || $user->roles()->whereHas('permissions', fn ($query) => $query->whereIn('name', $permissions))->exists();
    }

    public function assertPublicMutation(User $user): void
    {
        if ($this->isInternal($user)) {
            throw new AccountSecurityException('protected_account', 'Use the internal account maintenance procedure.', 403);
        }
    }

    /** The caller holds the user row lock; audit runs after the commit. */
    public function revokeLocked(User $user): void
    {
        $user->forceFill([
            'auth_version' => (int) $user->auth_version + 1,
            'remember_token' => null,
        ])->save();
        $user->tokens()->delete();
        Otp::query()->where('user_id', $user->id)->delete();
        app(OtpService::class)->delete($user->email);
        DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $user->email)->delete();
    }

    public function revoke(User $snapshot, string $event = 'auth.sessions_revoked', ?User $actor = null): void
    {
        $this->locked($snapshot, function (User $user) use ($event, $actor): void {
            $this->revokeLocked($user);
            $this->auditAfterCommit($event, $user, $actor);
        });
    }

    public function loginWeb(User $snapshot, Session $session): void
    {
        $this->locked($snapshot, function (User $user) use ($session): void {
            Auth::guard('web')->login($user);
            $session->regenerate();
            $session->put('auth_version.web', (int) $user->auth_version);
            $session->put('auth_context.web', Str::random(40));
        });
    }

    public function auditAfterCommit(string $event, User $subject, ?User $actor = null, array $metadata = []): void
    {
        DB::afterCommit(fn () => audit_log($event, $subject, ['user' => $actor ?? $subject, 'metadata' => $metadata]));
    }
}
