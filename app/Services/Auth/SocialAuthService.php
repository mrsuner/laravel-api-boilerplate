<?php

namespace App\Services\Auth;

use App\Enums\SecurityPurpose;
use App\Exceptions\AccountSecurityException;
use App\Http\Controllers\Api\Auth\Concerns\HandlesSocialiteAuth;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class SocialAuthService
{
    use HandlesSocialiteAuth;

    public function __construct(private readonly AccountSecurity $security, private readonly SecurityChallengeService $challenges) {}

    public function login(SocialiteUser $socialUser, string $provider): User
    {
        return DB::transaction(function () use ($socialUser, $provider): User {
            $user = $this->findOrCreateUser($socialUser, $provider);

            return $this->security->locked($user, function (User $locked): User {
                $locked->update(['last_login_at' => now()]);

                return $locked;
            });
        });
    }

    public function beginLink(User $snapshot, string $context, string $provider, array $credentials): string
    {
        return $this->security->locked($snapshot, function (User $user) use ($context, $provider, $credentials): mixed {
            if ($failure = $this->challenges->verify($user, $context, SecurityPurpose::SocialLink, $provider, $credentials)) {
                return $failure;
            }

            return $this->challenges->issueLinkState($user, $context, $provider);
        });
    }

    public function link(User $snapshot, string $provider, SocialiteUser $socialUser): SocialAccount
    {
        return $this->security->locked($snapshot, function (User $user) use ($provider, $socialUser): SocialAccount {
            $this->security->assertPublicMutation($user);
            if (SocialAccount::query()->where('provider', $provider)->where('provider_id', $socialUser->getId())->exists()) {
                throw new AccountSecurityException('social_identity_linked', 'This social account is already linked.');
            }
            $account = $user->socialAccounts()->create([
                'provider' => $provider, 'provider_id' => $socialUser->getId(),
                'provider_email' => $socialUser->getEmail(), 'name' => $socialUser->getName(),
                'avatar' => $socialUser->getAvatar(), 'access_token' => $socialUser->token,
                'refresh_token' => $socialUser->refreshToken ?? null,
                'token_expires_at' => isset($socialUser->expiresIn) ? now()->addSeconds($socialUser->expiresIn) : null,
            ]);
            $this->security->auditAfterCommit('auth.social_linked', $user, metadata: ['provider' => $provider]);

            return $account;
        });
    }

    public function unlink(User $snapshot, string $context, string $provider, array $credentials): void
    {
        $this->security->locked($snapshot, function (User $user) use ($context, $provider, $credentials): mixed {
            $account = $user->socialAccounts()->where('provider', $provider)->first();
            abort_unless($account, 404, 'Social account not found.');
            if ($failure = $this->challenges->verify($user, $context, SecurityPurpose::SocialUnlink, $provider, $credentials)) {
                return $failure;
            }
            $otherProviders = array_keys(array_filter(config('boilerplate.auth.socialite_providers', [])));
            $otherSocial = $user->socialAccounts()->where('provider', '!=', $provider)->whereIn('provider', $otherProviders)->exists();
            $otp = config('boilerplate.auth.otp_auth_enabled', true) && $user->hasVerifiedEmail();
            $password = config('boilerplate.auth.password_auth_enabled', true) && $user->password && isset($credentials['current_password'])
                && Hash::check($credentials['current_password'], $user->password);
            if (! $otherSocial && ! $otp && ! $password) {
                throw new AccountSecurityException('last_authentication_method', 'Cannot unlink the last authentication method. Please set a password first.');
            }
            $account->delete();
            $this->security->auditAfterCommit('auth.social_unlinked', $user, metadata: ['provider' => $provider]);

            return null;
        });
    }
}
