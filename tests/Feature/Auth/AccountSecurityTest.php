<?php

namespace Tests\Feature\Auth;

use App\Mail\PasswordResetConfirmation;
use App\Mail\SecurityCode;
use App\Models\Otp;
use App\Models\Role;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\SecurityChallengeService;
use App\Services\Otp\Contracts\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['boilerplate.auth.socialite_providers.github' => true]);
    }

    private function signIn(?User $user = null): User
    {
        $user ??= User::factory()->create();
        $this->withToken($user->createToken('test')->plainTextToken);
        $this->app['auth']->forgetGuards();

        return $user;
    }

    private function challenge(string $purpose, ?string $provider = null): array
    {
        $response = $this->postJson('/api/v1/auth/account/security-challenges', array_filter(compact('purpose', 'provider')));
        $response->assertOk()->assertJsonMissingPath('data.code');
        $mail = Mail::sent(SecurityCode::class)->last();

        return ['challenge_id' => $response->json('data.challenge_id'), 'challenge_code' => $mail->code];
    }

    public function test_passwordless_setup_revokes_every_token_and_clears_old_recovery_material(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null, 'remember_token' => 'old-remember']));
        $user->createToken('other');
        $reset = Password::createToken($user);
        app(OtpService::class)->create($user->email);
        $credentials = $this->challenge('password_setup');
        $this->postJson('/api/v1/auth/account/password', $credentials + ['password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123'])
            ->assertOk();
        $user->refresh();
        $this->assertTrue(Hash::check('Newpassword123', $user->password));
        $this->assertSame(1, $user->auth_version);
        $this->assertNull($user->remember_token);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, Otp::query()->count());
        $this->assertFalse(Password::tokenExists($user, $reset));
        Mail::assertSent(PasswordResetConfirmation::class, function ($mail) use ($user): bool {
            $this->assertStringNotContainsString('Newpassword123', $mail->render());

            return $mail->hasTo($user->email);
        });
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_setup_validates_password_and_never_overwrites_existing_password(): void
    {
        $this->signIn();
        $this->postJson('/api/v1/auth/account/password', ['password' => 'x'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/account/password', [
            'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            'challenge_id' => (string) Str::ulid(), 'challenge_code' => '123456',
        ])->assertUnprocessable()->assertJsonPath('error_code', 'password_already_set');
    }

    public function test_challenge_failures_persist_attempts_across_requests_and_resend_does_not_reset_account_budget(): void
    {
        $this->signIn(User::factory()->create(['password' => null]));
        $credentials = $this->challenge('password_setup');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/account/password', [
                'challenge_id' => $credentials['challenge_id'], 'challenge_code' => '000000',
                'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            ])->assertUnprocessable();
        }
        $this->assertSame(5, Otp::findOrFail($credentials['challenge_id'])->attempts);
        $this->postJson('/api/v1/auth/account/password', $credentials + [
            'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
        ])->assertUnprocessable();
        $new = $this->challenge('password_setup');
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/account/password', [
                'challenge_id' => $new['challenge_id'], 'challenge_code' => '000000',
                'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
            ])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/v1/auth/account/password', $new + [
            'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
        ])->assertStatus(429);
    }

    public function test_challenges_cannot_cross_token_purpose_or_user_and_login_otp_is_not_a_security_code(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $credentials = $this->challenge('password_setup');
        $other = $user->createToken('other')->plainTextToken;
        $this->withToken($other);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/account/password', $credentials + ['password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/app/otp/verify', ['email' => $user->email, 'token' => $credentials['challenge_code']])->assertUnprocessable();
        $this->signIn(User::factory()->create(['password' => null]));
        $this->postJson('/api/v1/auth/account/password', $credentials + ['password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123'])->assertUnprocessable();
    }

    public function test_expired_challenge_and_revoked_version_cannot_set_password(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => null]));
        $credentials = $this->challenge('password_setup');
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/account/password', $credentials + ['password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123'])->assertUnprocessable();
        app(AccountSecurity::class)->revoke($user);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/account/security')->assertUnauthorized();
    }

    public function test_social_challenge_cannot_change_purpose_or_provider_or_survive_version_change(): void
    {
        config(['boilerplate.auth.socialite_providers.google' => true]);
        $user = $this->signIn();
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'github', 'provider_id' => 'bound']);
        $proof = $this->challenge('social_link', 'github');
        $this->deleteJson('/api/v1/auth/app/social/github/unlink', $proof)->assertUnprocessable();
        $this->postJson('/api/v1/auth/app/social/google/link', $proof)->assertUnprocessable();
        $user->increment('auth_version');
        $this->signIn($user->fresh());
        $this->postJson('/api/v1/auth/app/social/github/link', $proof)->assertUnprocessable();
        $this->assertDatabaseHas('social_accounts', ['user_id' => $user->id, 'provider_id' => 'bound']);
    }

    public function test_forgot_password_uses_same_response_for_eligible_missing_inactive_and_internal_accounts(): void
    {
        Role::create(['name' => 'admin']);
        $active = User::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $internal = User::factory()->create();
        $internal->addRole('admin');
        $expected = null;
        foreach ([$active->email, 'missing@example.com', $inactive->email, $internal->email] as $email) {
            $response = $this->postJson('/api/v1/auth/app/forgot-password', ['email' => $email])->assertOk();
            $expected ??= $response->json();
            $this->assertSame($expected, $response->json());
        }
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
    }

    public function test_security_email_independent_of_login_otp_and_respects_its_own_gate(): void
    {
        config(['boilerplate.auth.otp_auth_enabled' => false]);
        $this->signIn(User::factory()->create(['password' => null]));
        $this->challenge('password_setup');
        config(['boilerplate.auth.security.otp_enabled' => false]);
        $this->postJson('/api/v1/auth/account/security-challenges', ['purpose' => 'password_setup'])->assertNotFound();
        $this->postJson('/api/v1/auth/account/logout-all')->assertOk();
    }

    public function test_challenge_requires_verified_email_and_cannot_choose_recipient(): void
    {
        $this->signIn(User::factory()->unverified()->create(['password' => null]));
        $this->postJson('/api/v1/auth/account/security-challenges', ['purpose' => 'password_setup'])->assertForbidden();
        $this->postJson('/api/v1/auth/account/security-challenges', ['purpose' => 'password_setup', 'email' => 'other@example.com'])->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_logout_all_needs_no_password_and_inactive_accounts_cannot_use_existing_token(): void
    {
        $user = $this->signIn();
        $user->createToken('other');
        $this->postJson('/api/v1/auth/account/logout-all')->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->signIn($user->fresh());
        $user->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('error_code', 'account_inactive');
    }

    public function test_internal_credential_replacement_is_blocked_but_product_login_remains_available(): void
    {
        Role::create(['name' => 'admin']);
        $user = User::factory()->create();
        $user->addRole('admin');
        $token = Password::createToken($user);
        $this->postJson('/api/v1/auth/app/forgot-password', ['email' => $user->email])->assertOk();
        Mail::assertNothingSent();
        $this->postJson('/api/v1/auth/app/reset-password', [
            'email' => $user->email, 'token' => $token, 'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
        ])->assertUnprocessable();
        $this->signIn($user);
        $this->postJson('/api/v1/auth/app/change-password', [
            'current_password' => 'password', 'password' => 'Newpassword123', 'password_confirmation' => 'Newpassword123',
        ])->assertForbidden();
        $this->getJson('/api/v1/auth/account/security')->assertOk()->assertJsonMissingPath('data.password');
        $this->postJson('/api/v1/auth/account/logout-all')->assertOk();
        $this->postJson('/api/v1/auth/app/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_unauthenticated_and_feature_disabled_security_requests_are_rejected(): void
    {
        $this->postJson('/api/v1/auth/account/logout-all')->assertUnauthorized();
        $this->getJson('/api/v1/auth/account/security')->assertUnauthorized();
        $this->signIn(User::factory()->create(['password' => null]));
        config(['boilerplate.auth.password_auth_enabled' => false]);
        $this->postJson('/api/v1/auth/account/security-challenges', ['purpose' => 'password_setup'])->assertNotFound();
    }

    public function test_email_normalization_and_nullable_password_login(): void
    {
        $user = User::factory()->create(['email' => 'Case+Tag@EXAMPLE.COM']);
        $this->assertSame('Case+Tag@example.com', $user->email);
        $this->postJson('/api/v1/auth/app/login', ['email' => ' Case+Tag@EXAMPLE.COM ', 'password' => 'password'])->assertOk();
        $user->update(['password' => null]);
        $this->postJson('/api/v1/auth/app/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
    }

    public function test_explicit_social_link_journey_requires_original_credentials_and_single_use_state(): void
    {
        $user = $this->signIn();
        Socialite::shouldReceive('driver')->with('github')->andReturn(Mockery::mock([
            'stateless' => Mockery::mock(['redirect' => Mockery::mock(['getTargetUrl' => 'https://github.com/authorize'])]),
        ]));
        $this->postJson('/api/v1/auth/app/social/github/link')->assertUnprocessable();
        $response = $this->postJson('/api/v1/auth/app/social/github/link', ['current_password' => 'password'])->assertOk();
        parse_str(parse_url($response->json('data.redirect_url'), PHP_URL_QUERY), $query);
        $social = Mockery::mock(SocialiteUser::class);
        $social->shouldReceive('getId')->andReturn('new-id');
        $social->shouldReceive('getEmail')->andReturn('external@example.com');
        $social->shouldReceive('getName')->andReturn('Example');
        $social->shouldReceive('getAvatar')->andReturn(null);
        $social->token = 'synthetic-provider-token';
        Socialite::swap(Mockery::mock()->shouldReceive('driver')->with('github')->andReturn(Mockery::mock([
            'stateless' => Mockery::mock(['user' => $social]),
        ]))->getMock());
        $this->postJson('/api/v1/auth/app/social/github/link/callback', ['code' => 'provider-code', 'state' => $query['state']])->assertOk();
        $this->assertDatabaseHas('social_accounts', ['user_id' => $user->id, 'provider_id' => 'new-id']);
        $this->postJson('/api/v1/auth/app/social/github/link/callback', ['code' => 'provider-code', 'state' => $query['state']])->assertUnprocessable();
    }

    public function test_unlink_does_not_count_unknown_hash_or_disabled_methods_as_fallback(): void
    {
        $user = $this->signIn(User::factory()->create(['password' => Hash::make(Str::random(32))]));
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'github', 'provider_id' => 'one']);
        config(['boilerplate.auth.otp_auth_enabled' => false]);
        $credentials = $this->challenge('social_unlink', 'github');
        $this->deleteJson('/api/v1/auth/app/social/github/unlink', $credentials)->assertUnprocessable()->assertJsonPath('error_code', 'last_authentication_method');
        $this->assertSame(1, $user->socialAccounts()->count());
        config(['boilerplate.auth.otp_auth_enabled' => true]);
        $credentials = $this->challenge('social_unlink', 'github');
        $this->deleteJson('/api/v1/auth/app/social/github/unlink', $credentials)->assertOk();
    }

    public function test_unlink_supports_password_otp_and_social_fallbacks_and_rejects_disabled_fallback(): void
    {
        foreach (['password', 'otp', 'social', 'disabled_social'] as $fallback) {
            config([
                'boilerplate.auth.otp_auth_enabled' => $fallback === 'otp',
                'boilerplate.auth.password_auth_enabled' => $fallback === 'password',
                'boilerplate.auth.socialite_providers.google' => $fallback === 'social',
            ]);
            $user = $this->signIn(User::factory()->create($fallback === 'password' ? [] : ['password' => null]));
            SocialAccount::create(['user_id' => $user->id, 'provider' => 'github', 'provider_id' => 'github-'.$user->id]);
            if (in_array($fallback, ['social', 'disabled_social'])) {
                SocialAccount::create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'google-'.$user->id]);
            }
            $proof = $fallback === 'password' ? ['current_password' => 'password'] : $this->challenge('social_unlink', 'github');
            $response = $this->deleteJson('/api/v1/auth/app/social/github/unlink', $proof);
            if ($fallback === 'disabled_social') {
                $response->assertUnprocessable()->assertJsonPath('error_code', 'last_authentication_method');
            } else {
                $response->assertOk();
            }
            $this->assertSame($fallback === 'disabled_social', $user->socialAccounts()->where('provider', 'github')->exists());
        }
    }

    public function test_another_context_and_promotion_cannot_complete_link_state(): void
    {
        $user = $this->signIn();
        $token = $user->tokens()->first();
        $state = app(SecurityChallengeService::class)->issueLinkState($user, hash('sha256', 'token:'.$token->id), 'github');
        $this->signIn($user);
        $this->postJson('/api/v1/auth/app/social/github/link/callback', ['code' => 'x', 'state' => $state])->assertUnprocessable();
        Role::create(['name' => 'admin']);
        $user->addRole('admin');
        $this->postJson('/api/v1/auth/app/social/github/link/callback', ['code' => 'x', 'state' => $state])->assertForbidden();
    }
}
