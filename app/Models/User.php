<?php

namespace App\Models;

use App\Enums\PushProvider;
use App\Mail\PasswordResetLink;
use App\Mail\VerifyEmail;
use App\Services\Auth\AccountSecurity;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Laratrust\Contracts\LaratrustUser;
use Laratrust\Traits\HasRolesAndPermissions;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;

class User extends Authenticatable implements LaratrustUser, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens { createToken as private createSanctumToken; }

    use HasFactory, HasRolesAndPermissions, HasUlids, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $attributes = ['auth_version' => 0];

    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar_url',
        'last_login_at',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'auth_version',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'auth_version' => 'integer',
        ];
    }

    public static function normalizeEmail(string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');

        return $at === false ? $email : substr($email, 0, $at).'@'.strtolower(substr($email, $at + 1));
    }

    public function setEmailAttribute(string $email): void
    {
        $this->attributes['email'] = self::normalizeEmail($email);
    }

    public function createToken($name, array $abilities = ['*'], ?\DateTimeInterface $expiresAt = null): NewAccessToken
    {
        return app(AccountSecurity::class)->locked($this,
            fn (User $user) => $user->createSanctumToken($name, $abilities, $expiresAt));
    }

    /**
     * Get the social accounts for the user.
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Get the push-notification devices registered to the user.
     */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    /**
     * Route FCM notifications to every Firebase token the user has registered.
     *
     * The FCM channel multicasts to the returned tokens, so a single
     * notification reaches all of the user's Android/iOS/web installs.
     *
     * @return list<string>
     */
    public function routeNotificationForFcm(Notification $notification): array
    {
        return $this->devices()
            ->forProvider(PushProvider::Fcm)
            ->pluck('push_token')
            ->all();
    }

    /**
     * Send the password reset notification with a custom mail.
     */
    public function sendPasswordResetNotification($token): void
    {
        $frontendUrl = config('boilerplate.auth.frontend_url');
        $resetPath = config('boilerplate.auth.password_reset_url');
        $url = "{$frontendUrl}{$resetPath}?token={$token}&email=".urlencode($this->email);

        Mail::to($this->email)->send(new PasswordResetLink($url, $this->name));
    }

    /**
     * Override Laravel's default verification notification with our Mailable
     * and gate it on boilerplate.auth.email_verification.enabled. The
     * Registered event listener calls this after registration, so toggling
     * the config flag is enough to opt in or out of verification emails.
     */
    public function sendEmailVerificationNotification(): void
    {
        if (! config('boilerplate.auth.email_verification.enabled', true)) {
            return;
        }

        $expiry = (int) config('boilerplate.auth.email_verification.expire_minutes', 60);

        $url = URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes($expiry),
            [
                'id' => $this->getKey(),
                'hash' => sha1($this->getEmailForVerification()),
            ],
        );

        Mail::to($this->email)->send(new VerifyEmail($url, $this->name));
    }
}
