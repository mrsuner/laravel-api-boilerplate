<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * @group Internal Admin — Authentication
 *
 * Issues and revokes admin-scoped Sanctum tokens for the internal admin API.
 */
class AdminAuthController extends Controller
{
    /**
     * Login
     *
     * Authenticate an admin and return an admin-scoped Sanctum token. Failure
     * reasons are deliberately opaque: a non-admin or wrong password both
     * return the same generic "Invalid credentials." message.
     *
     * @unauthenticated
     */
    public function login(AdminLoginRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $user = User::query()->where('email', $request->input('email'))->lockForUpdate()->first();
            if (! $user || ! $user->password || ! Hash::check($request->input('password'), $user->password) || ! $user->hasRole('admin')) {
                return $this->respondError(401, 'Invalid credentials.');
            }
            if (! $user->is_active) {
                return $this->respondError(403, 'Account is inactive.');
            }
            $user->tokens()->where('name', 'admin-session')->delete();
            $token = $user->createToken('admin-session', [(string) config('boilerplate.admin.token_ability', 'admin')],
                now()->addHours((int) config('boilerplate.admin.token_ttl_hours', 8)));
            app(AccountSecurity::class)->auditAfterCommit('admin.login', $user);

            return $this->respondOk([
                'access_token' => $token->plainTextToken,
                'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
                'user' => AdminUserResource::make($user->load('roles')),
            ]);
        });
    }

    /**
     * Logout
     *
     * Revoke the current admin session token.
     *
     * @authenticated
     */
    public function logout(Request $request): JsonResponse
    {
        audit_log('admin.logout', $request->user());

        $request->user()->currentAccessToken()->delete();

        return $this->respondOk(message: 'Logged out.');
    }

    /**
     * Me
     *
     * Return the authenticated admin's profile.
     *
     * @authenticated
     */
    public function me(Request $request): JsonResponse
    {
        return $this->respondOk(
            AdminUserResource::make($request->user()->load('roles'))
        );
    }
}
