<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\AccountSecurity;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountAccess
{
    public function __construct(private readonly AccountSecurity $security) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        if (! $user instanceof User) {
            return $next($request);
        }
        $fresh = User::query()->findOrFail($user->id);
        $this->security->assertCurrent($fresh, (int) $user->auth_version);
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken && $token->exists) {
            if (! $user->tokens()->whereKey($token->getKey())->exists()) {
                throw new AuthenticationException;
            }
            $context = 'token:'.$token->getKey();
        } else {
            if (! $request->hasSession() || $request->session()->get('auth_version.web') !== (int) $fresh->auth_version) {
                throw new AuthenticationException('Authentication has been revoked.');
            }
            $context = 'web:'.$request->session()->get('auth_context.web', '');
        }
        $request->attributes->set('account_context', hash('sha256', $context));

        return $next($request);
    }
}
