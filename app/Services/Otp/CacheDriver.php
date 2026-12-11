<?php

namespace App\Services\Otp;

use App\Services\Otp\Contracts\OtpService;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use LogicException;

class CacheDriver implements OtpService
{
    public function create(string $identifier): string
    {
        return $this->synchronized($identifier, function ($cache, string $key) use ($identifier): string {
            $length = (int) config('boilerplate.auth.otp_length', 6);
            $token = (string) random_int(10 ** ($length - 1), 10 ** $length - 1);
            $cache->put($key, ['hash' => DatabaseDriver::digest($identifier, $token)], now()->addMinutes((int) config('boilerplate.auth.otp_expiry_minutes', 10)));

            return $token;
        });
    }

    public function verify(string $identifier, string $token): bool
    {
        return $this->synchronized($identifier, function ($cache, string $key) use ($identifier, $token): bool {
            $stored = $cache->get($key);
            if (! is_array($stored) || ! hash_equals((string) ($stored['hash'] ?? ''), DatabaseDriver::digest($identifier, $token))) {
                return false;
            }
            $cache->forget($key);

            return true;
        });
    }

    public function delete(string $identifier): void
    {
        $this->synchronized($identifier, fn ($cache, string $key) => $cache->forget($key));
    }

    private function synchronized(string $identifier, Closure $operation): mixed
    {
        $cache = Cache::store(config('boilerplate.auth.otp_cache_store'));
        if (! $cache->getStore() instanceof LockProvider) {
            throw new LogicException('The OTP cache store must support atomic locks.');
        }
        $key = 'otp:'.hash('sha256', $identifier);

        return $cache->lock($key.':lock', 10)->block(5, fn () => $operation($cache, $key));
    }
}
