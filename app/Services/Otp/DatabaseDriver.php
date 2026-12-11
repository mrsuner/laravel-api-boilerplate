<?php

namespace App\Services\Otp;

use App\Models\Otp;
use App\Services\Otp\Contracts\OtpService;

class DatabaseDriver implements OtpService
{
    public function create(string $identifier): string
    {
        $length = (int) config('boilerplate.auth.otp_length', 6);
        $token = (string) random_int(10 ** ($length - 1), 10 ** $length - 1);
        Otp::query()->updateOrCreate(['identifier' => $identifier, 'purpose' => 'login'], [
            'token' => self::digest($identifier, $token),
            'expires_at' => now()->addMinutes((int) config('boilerplate.auth.otp_expiry_minutes', 10)),
        ]);

        return $token;
    }

    public function verify(string $identifier, string $token): bool
    {
        return Otp::query()->where('identifier', $identifier)->where('purpose', 'login')
            ->where('token', self::digest($identifier, $token))->where('expires_at', '>', now())->delete() === 1;
    }

    public function delete(string $identifier): void
    {
        Otp::query()->where('identifier', $identifier)->where('purpose', 'login')->delete();
    }

    public static function digest(string $identifier, string $token): string
    {
        return hash_hmac('sha256', $identifier.'|'.$token, (string) config('app.key'));
    }
}
