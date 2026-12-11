<?php

namespace App\Jobs;

use App\Mail\SecurityCode;
use App\Models\Otp;
use App\Services\Otp\DatabaseDriver;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

class SendSecurityCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $challengeId, private readonly string $code) {}

    public function handle(): void
    {
        $challenge = Otp::query()->with('user')->find($this->challengeId);
        if (! $challenge || ! $challenge->user || ! $challenge->user->is_active || $challenge->consumed_at
            || $challenge->expires_at->lessThanOrEqualTo(now()) || (int) $challenge->user->auth_version !== (int) $challenge->auth_version
            || ! hash_equals($challenge->token, DatabaseDriver::digest($challenge->identifier, $this->code))) {
            return;
        }
        Mail::to($challenge->user->email)->send(new SecurityCode($this->code, $challenge->purpose));
    }
}
