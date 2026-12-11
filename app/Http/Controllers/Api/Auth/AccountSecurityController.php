<?php

namespace App\Http\Controllers\Api\Auth;

use App\Enums\SecurityPurpose;
use App\Exceptions\AccountSecurityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SecurityChallengeRequest;
use App\Http\Requests\Auth\SetupPasswordRequest;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\SecurityChallengeService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * @group Account Security
 *
 * @authenticated
 */
class AccountSecurityController extends Controller
{
    public function __construct(private readonly AccountSecurity $security, private readonly SecurityChallengeService $challenges) {}

    /**
     * Get account security status
     *
     * @response 200 {"data":{"has_password":false,"email_verified":true,"social_providers":[],"security_otp_enabled":true}}
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->respondOk([
            'has_password' => $user->password !== null, 'email_verified' => $user->hasVerifiedEmail(),
            'social_providers' => $user->socialAccounts()->pluck('provider'),
            'security_otp_enabled' => (bool) config('boilerplate.auth.security.otp_enabled', true),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Request an operation-bound security code
     *
     * Delivery uses the current verified email. No code appears in the response.
     *
     * @bodyParam purpose string required password_setup, social_link, or social_unlink. Example: password_setup
     * @bodyParam provider string Required for social operations; an enabled provider. Example: github
     *
     * @response 200 {"message":"Security verification sent.","data":{"challenge_id":"01M00000000000000000000000","expires_at":"2026-11-01T12:10:00Z"}}
     * @response 403 {"message":"Verify your email before requesting a security challenge.","error_code":"email_unverified"}
     */
    public function challenge(SecurityChallengeRequest $request): JsonResponse
    {
        $purpose = SecurityPurpose::from($request->validated('purpose'));
        if ($purpose === SecurityPurpose::PasswordSetup) {
            abort_unless(config('boilerplate.auth.password_auth_enabled', true), 404);
            if ($request->user()->password !== null) {
                throw new AccountSecurityException('password_already_set', 'Use the change-password flow.');
            }
        } else {
            abort_unless(config('boilerplate.auth.socialite_enabled'), 404);
        }
        $data = $this->challenges->issue($request->user(), $request->attributes->get('account_context'), $purpose,
            $purpose === SecurityPurpose::PasswordSetup ? null : $request->validated('provider'));

        return $this->respondOk($data, 'Security verification sent.')->header('Cache-Control', 'no-store');
    }

    /**
     * Revoke all logins
     *
     * Requires a valid login; no additional password. The current login also expires.
     *
     * @response 200 {"message":"All sessions revoked."}
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $this->security->revoke($request->user());

        return $this->respondOk(message: 'All sessions revoked.');
    }

    /**
     * Set the first local password
     *
     * Requires a password_setup challenge on this login. Existing passwords and
     * protected internal accounts cannot use this endpoint. Success revokes all logins.
     *
     * @bodyParam challenge_id string required ULID returned by security-challenges. Example: 01M00000000000000000000000
     * @bodyParam challenge_code string required Six-digit code delivered by email. Example: 123456
     * @bodyParam password string required New password matching the configured policy. Example: Newpassword123
     * @bodyParam password_confirmation string required Matching password confirmation. Example: Newpassword123
     *
     * @response 200 {"message":"Password set. Sign in again."}
     * @response 422 {"message":"Invalid or expired security challenge.","error_code":"invalid_security_credentials"}
     */
    public function setupPassword(SetupPasswordRequest $request): JsonResponse
    {
        abort_unless(config('boilerplate.auth.password_auth_enabled', true), 404);
        $this->security->locked($request->user(), function (User $user) use ($request): mixed {
            $this->security->assertPublicMutation($user);
            if ($user->password !== null) {
                throw new AccountSecurityException('password_already_set', 'Use the change-password flow.');
            }
            if ($failure = $this->challenges->verify($user, $request->attributes->get('account_context'), SecurityPurpose::PasswordSetup, null, $request->validated())) {
                return $failure;
            }
            $user->update(['password' => Hash::make($request->validated('password'))]);
            $this->security->revokeLocked($user);
            $this->security->auditAfterCommit('auth.password_set', $user);
            DB::afterCommit(fn () => event(new PasswordReset($user)));

            return null;
        });

        return $this->respondOk(message: 'Password set. Sign in again.');
    }
}
