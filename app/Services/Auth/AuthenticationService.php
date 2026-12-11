<?php

namespace App\Services\Auth;

use App\Exceptions\AccountSecurityException;
use App\Jobs\SendPasswordResetLink;
use App\Models\User;
use App\Services\Otp\Contracts\OtpService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthenticationService
{
    public function __construct(private readonly AccountSecurity $security) {}

    public function register(array $input): User
    {
        return DB::transaction(function () use ($input): User {
            $user = User::create([
                'name' => $input['name'], 'email' => $input['email'],
                'password' => Hash::make($input['password']), 'is_active' => true,
            ]);
            DB::afterCommit(fn () => event(new Registered($user)));

            return $user;
        });
    }

    public function passwordLogin(string $email, string $password, string $guard): User
    {
        return DB::transaction(function () use ($email, $password, $guard): User {
            $user = User::query()->where('email', User::normalizeEmail($email))->lockForUpdate()->first();
            if (! $user || ! $user->password || ! Hash::check($password, $user->password)) {
                throw ValidationException::withMessages(['email' => ['The provided credentials are incorrect.']]);
            }
            $this->security->assertCurrent($user, (int) $user->auth_version);
            if (config('boilerplate.auth.email_verification.required_for_login') && ! $user->hasVerifiedEmail()) {
                throw new AccountSecurityException('email_unverified', 'Email address has not been verified.', 403);
            }
            $user->update(['last_login_at' => now()]);
            if ($guard !== 'web') {
                DB::afterCommit(fn () => event(new Login($guard, $user, false)));
            }

            return $user;
        });
    }

    public function otpLogin(string $email, string $code, string $guard): User
    {
        return DB::transaction(function () use ($email, $code, $guard): User {
            $email = User::normalizeEmail($email);
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if ($user) {
                $this->security->assertCurrent($user, (int) $user->auth_version);
            }
            if (! app(OtpService::class)->verify($email, $code)) {
                throw ValidationException::withMessages(['token' => ['Invalid or expired OTP.']]);
            }
            if (! $user) {
                $user = User::create(['email' => $email, 'name' => explode('@', $email)[0], 'password' => null, 'is_active' => true]);
                DB::afterCommit(fn () => event(new Registered($user)));
            }
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                DB::afterCommit(fn () => event(new Verified($user)));
            }
            $user->update(['last_login_at' => now()]);
            if ($guard !== 'web') {
                DB::afterCommit(fn () => event(new Login($guard, $user, false)));
            }

            return $user;
        });
    }

    public function requestPasswordReset(string $email): void
    {
        SendPasswordResetLink::dispatch(User::normalizeEmail($email));
    }

    public function resetPassword(array $input): void
    {
        $user = User::query()->where('email', $input['email'])->first();
        if (! $user || ! $user->is_active || $this->security->isInternal($user)) {
            throw ValidationException::withMessages(['email' => ['This password reset token is invalid.']]);
        }
        $this->security->locked($user, function (User $locked) use ($input): void {
            $this->security->assertPublicMutation($locked);
            if (! Password::broker()->getRepository()->exists($locked, $input['token'])) {
                throw ValidationException::withMessages(['email' => ['This password reset token is invalid.']]);
            }
            $locked->update(['password' => Hash::make($input['password'])]);
            $this->security->revokeLocked($locked);
            $this->security->auditAfterCommit('auth.password_reset', $locked);
            DB::afterCommit(fn () => event(new PasswordReset($locked)));
        });
    }

    public function changePassword(User $snapshot, string $current, string $password): void
    {
        $this->security->locked($snapshot, function (User $user) use ($current, $password): void {
            $this->security->assertPublicMutation($user);
            if (! $user->password || ! Hash::check($current, $user->password)) {
                throw ValidationException::withMessages(['current_password' => ['The current password is incorrect.']]);
            }
            $user->update(['password' => Hash::make($password)]);
            $this->security->revokeLocked($user);
            $this->security->auditAfterCommit('auth.password_changed', $user);
            DB::afterCommit(fn () => event(new PasswordReset($user)));
        });
    }
}
