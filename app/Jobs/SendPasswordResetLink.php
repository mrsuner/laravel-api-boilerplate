<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\AccountSecurity;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $email)
    {
        $this->afterCommit();
    }

    public function handle(AccountSecurity $security): void
    {
        $user = User::query()->where('email', $this->email)->first();
        if ($user && $user->is_active && ! $security->isInternal($user)) {
            Password::sendResetLink(['email' => $this->email]);
        }
    }
}
