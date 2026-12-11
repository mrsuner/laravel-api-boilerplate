<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\OtpRequest;
use App\Http\Requests\Auth\OtpVerifyRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Mail\LoginOtp;
use App\Models\User;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\AuthenticationService;
use App\Services\Otp\Contracts\OtpService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

/**
 * @group Web Authentication
 *
 * Cookie-based authentication APIs for Single Page Applications (SPA)
 */
class WebAuthController extends Controller
{
    public function __construct(private readonly AuthenticationService $authentication,
        private readonly AccountSecurity $security) {}

    /**
     * Register
     *
     * Create a new user account and establish a session.
     *
     * @unauthenticated
     *
     * @bodyParam name string required The user's full name. Example: John Doe
     * @bodyParam email string required The user's email address. Must be unique. Example: john@example.com
     * @bodyParam password string required The password. Must be at least 8 characters. Example: secretpassword
     * @bodyParam password_confirmation string required Password confirmation. Must match password. Example: secretpassword
     *
     * @response 200 {
     *   "user": {"id": 1, "name": "John Doe", "email": "john@example.com"},
     *   "message": "Registered successfully."
     * }
     * @response 422 scenario="Validation error" {
     *   "message": "The given data was invalid.",
     *   "errors": {"email": ["This email is already registered."]}
     * }
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $this->ensurePasswordAuthEnabled();
        $user = $this->authentication->register($request->validated());
        $this->security->loginWeb($user, $request->session());

        return $this->respondOk(['user' => $user], 'Registered successfully.');
    }

    /**
     * Login
     *
     * Authenticate user with email and password, establish a session.
     *
     * @unauthenticated
     *
     * @bodyParam email string required The user's email address. Example: john@example.com
     * @bodyParam password string required The user's password. Example: secretpassword
     *
     * @response 200 {
     *   "user": {"id": 1, "name": "John Doe", "email": "john@example.com"},
     *   "message": "Logged in successfully."
     * }
     * @response 403 scenario="Account inactive" {
     *   "message": "Account is inactive."
     * }
     * @response 422 scenario="Invalid credentials" {
     *   "message": "The given data was invalid.",
     *   "errors": {"email": ["The provided credentials are incorrect."]}
     * }
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $this->ensurePasswordAuthEnabled();
        $user = $this->authentication->passwordLogin($request->input('email'), $request->input('password'), 'web');
        $this->security->loginWeb($user, $request->session());

        return $this->respondOk(['user' => $user], 'Logged in successfully.');
    }

    /**
     * Request OTP
     *
     * Send a One-Time Password to the user's email for passwordless authentication.
     *
     * @unauthenticated
     *
     * @bodyParam email string required The email address to send the OTP to. Example: john@example.com
     *
     * @response 200 {
     *   "message": "OTP sent to your email."
     * }
     * @response 422 scenario="Validation error" {
     *   "message": "The given data was invalid.",
     *   "errors": {"email": ["The email field must be a valid email address."]}
     * }
     */
    public function requestOtp(OtpRequest $request, OtpService $otpService): JsonResponse
    {
        $this->ensureOtpAuthEnabled();
        $email = $request->input('email');
        $token = DB::transaction(function () use ($email, $otpService): string {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            return $otpService->create($email);
        });
        Mail::to($email)->send(new LoginOtp($token));

        return $this->respondOk(message: 'OTP sent to your email.');
    }

    /**
     * Verify OTP
     *
     * Verify the One-Time Password and establish a session.
     * Creates a new account if the email is not registered.
     *
     * @unauthenticated
     *
     * @bodyParam email string required The email address. Example: john@example.com
     * @bodyParam token string required The 6-digit OTP code. Example: 123456
     *
     * @response 200 {
     *   "user": {"id": 1, "name": "john", "email": "john@example.com"},
     *   "message": "Logged in successfully."
     * }
     * @response 403 scenario="Account inactive" {
     *   "message": "Account is inactive."
     * }
     * @response 422 scenario="Invalid OTP" {
     *   "message": "The given data was invalid.",
     *   "errors": {"token": ["Invalid or expired OTP."]}
     * }
     */
    public function verifyOtp(OtpVerifyRequest $request, OtpService $otpService): JsonResponse
    {
        $this->ensureOtpAuthEnabled();
        $user = $this->authentication->otpLogin($request->input('email'), $request->input('token'), 'web');
        $this->security->loginWeb($user, $request->session());

        return $this->respondOk(['user' => $user], 'Logged in successfully.');
    }

    /**
     * Forgot Password
     *
     * Send a password reset link to the user's email.
     *
     * @unauthenticated
     *
     * @bodyParam email string required The registered email address. Example: john@example.com
     *
     * @response 200 {
     *   "message": "If the account is eligible, a password reset link will be sent."
     * }
     * @response 422 scenario="Invalid email format" {
     *   "message": "The given data was invalid.",
     *   "errors": {"email": ["The email field must be a valid email address."]}
     * }
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->ensurePasswordAuthEnabled();
        $this->authentication->requestPasswordReset($request->input('email'));

        return $this->respondOk(message: 'If the account is eligible, a password reset link will be sent.');
    }

    /**
     * Reset Password
     *
     * Reset the user's password using the reset token.
     *
     * @unauthenticated
     *
     * @bodyParam token string required The password reset token from email. Example: abc123def456...
     * @bodyParam email string required The user's email address. Example: john@example.com
     * @bodyParam password string required The new password. Must be at least 8 characters. Example: newsecretpassword
     * @bodyParam password_confirmation string required Password confirmation. Must match password. Example: newsecretpassword
     *
     * @response 200 {
     *   "message": "Password has been reset successfully."
     * }
     * @response 422 scenario="Invalid token" {
     *   "message": "The given data was invalid.",
     *   "errors": {"email": ["This password reset token is invalid."]}
     * }
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->ensurePasswordAuthEnabled();
        $this->authentication->resetPassword($request->validated());

        return $this->respondOk(message: 'Password has been reset successfully.');
    }

    /**
     * Logout
     *
     * Destroy the current session.
     *
     * @authenticated
     *
     * @response 200 {
     *   "message": "Logged out successfully."
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        event(new Logout('web', $user));

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->respondOk(message: 'Logged out successfully.');
    }

    /**
     * Change Password
     *
     * Change the authenticated user's password.
     *
     * @authenticated
     *
     * @bodyParam current_password string required The current password. Example: oldsecretpassword
     * @bodyParam password string required The new password. Must be at least 8 characters. Example: newsecretpassword
     * @bodyParam password_confirmation string required New password confirmation. Must match password. Example: newsecretpassword
     *
     * @response 200 {
     *   "message": "Password changed successfully."
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 422 scenario="Wrong current password" {
     *   "message": "The given data was invalid.",
     *   "errors": {"current_password": ["The current password is incorrect."]}
     * }
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $this->ensurePasswordAuthEnabled();
        $this->authentication->changePassword($request->user(), $request->input('current_password'), $request->input('password'));

        return $this->respondOk(message: 'Password changed successfully.');
    }

    private function ensurePasswordAuthEnabled(): void
    {
        if (! config('boilerplate.auth.password_auth_enabled', true)) {
            abort(404);
        }
    }

    private function ensureOtpAuthEnabled(): void
    {
        if (! config('boilerplate.auth.otp_auth_enabled', true)) {
            abort(404);
        }
    }
}
