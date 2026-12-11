<?php

namespace App\Http\Controllers\Api\Auth\Concerns;

use App\Exceptions\AccountSecurityException;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

trait HandlesSocialiteAuth
{
    /**
     * Validate that the provider is configured and enabled.
     */
    protected function validateProvider(string $provider): void
    {
        if (! config('boilerplate.auth.socialite_enabled')) {
            throw new NotFoundHttpException('Social authentication is disabled.');
        }

        $providers = config('boilerplate.auth.socialite_providers', []);

        if (! isset($providers[$provider]) || ! $providers[$provider]) {
            throw new NotFoundHttpException("Provider [{$provider}] is not enabled.");
        }
    }

    /**
     * Get the list of enabled providers.
     *
     * @return array<string>
     */
    protected function getEnabledProviders(): array
    {
        $providers = config('boilerplate.auth.socialite_providers', []);

        return array_keys(array_filter($providers));
    }

    /**
     * Find or create a user from the Socialite user data.
     */
    protected function findOrCreateUser(SocialiteUser $socialUser, string $provider): User
    {
        // First, check if we have an existing social account
        $socialAccount = SocialAccount::where('provider', $provider)
            ->where('provider_id', $socialUser->getId())
            ->first();

        if ($socialAccount) {
            $user = User::query()->lockForUpdate()->findOrFail($socialAccount->user_id);
            app(AccountSecurity::class)->assertCurrent($user, (int) $user->auth_version);
            if (! SocialAccount::query()->whereKey($socialAccount->id)->where('user_id', $user->id)->exists()) {
                throw new AccountSecurityException('social_link_required', 'Sign in before linking this provider.', 409);
            }
            $this->updateSocialAccountTokens($socialAccount, $socialUser);

            return $user;
        }

        // No existing social account, check if user with same email exists
        $email = $socialUser->getEmail() === null ? null : User::normalizeEmail($socialUser->getEmail());

        if ($email === null || ! $this->socialEmailIsTrusted($socialUser, $provider)) {
            throw ValidationException::withMessages([
                'email' => ['The social account email is not verified by the provider.'],
            ]);
        }

        $user = $email ? User::where('email', $email)->first() : null;

        if ($user) {
            throw new AccountSecurityException('social_link_required', 'Sign in to your existing account before linking this provider.', 409);
        }

        if (! $user) {
            // Create a new user
            $user = User::create([
                'name' => $socialUser->getName() ?? $socialUser->getNickname() ?? explode('@', $email ?? 'user')[0],
                'email' => $email,
                'password' => null,
                'avatar_url' => $socialUser->getAvatar(),
                'is_active' => true,
            ]);

            $user->markEmailAsVerified();
            DB::afterCommit(fn () => event(new Registered($user)));
        }

        // Create the social account link
        $user->socialAccounts()->create([
            'provider' => $provider,
            'provider_id' => $socialUser->getId(),
            'provider_email' => $email,
            'name' => $socialUser->getName(),
            'avatar' => $socialUser->getAvatar(),
            'access_token' => $socialUser->token,
            'refresh_token' => $socialUser->refreshToken ?? null,
            'token_expires_at' => isset($socialUser->expiresIn)
                ? now()->addSeconds($socialUser->expiresIn)
                : null,
        ]);

        // Update avatar if user doesn't have one
        if (! $user->avatar_url && $socialUser->getAvatar()) {
            $user->update(['avatar_url' => $socialUser->getAvatar()]);
        }

        return $user;
    }

    /**
     * Update the social account tokens.
     */
    protected function updateSocialAccountTokens(SocialAccount $socialAccount, SocialiteUser $socialUser): void
    {
        $socialAccount->update([
            'access_token' => $socialUser->token,
            'refresh_token' => $socialUser->refreshToken ?? $socialAccount->refresh_token,
            'token_expires_at' => isset($socialUser->expiresIn)
                ? now()->addSeconds($socialUser->expiresIn)
                : null,
        ]);
    }

    private function socialEmailIsTrusted(SocialiteUser $socialUser, string $provider): bool
    {
        if ($provider === 'github') {
            return true;
        }

        $raw = $this->rawSocialiteUser($socialUser);

        return match ($provider) {
            'google', 'linkedin', 'linkedin-openid' => data_get($raw, 'email_verified') === true
                || data_get($raw, 'verified_email') === true,
            'facebook' => data_get($raw, 'verified') === true,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function rawSocialiteUser(SocialiteUser $socialUser): array
    {
        if (method_exists($socialUser, 'getRaw')) {
            $raw = $socialUser->getRaw();

            return is_array($raw) ? $raw : [];
        }

        $raw = $socialUser->user ?? [];

        return is_array($raw) ? $raw : [];
    }
}
