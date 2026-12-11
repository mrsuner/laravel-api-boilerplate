<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\Auth\Concerns\HandlesSocialiteAuth;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LinkSocialCallbackRequest;
use App\Http\Requests\Auth\SensitiveAuthRequest;
use App\Http\Requests\Auth\SocialCallbackRequest;
use App\Services\Auth\AccountSecurity;
use App\Services\Auth\SecurityChallengeService;
use App\Services\Auth\SocialAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;

/**
 * @group App Authentication - Social
 *
 * Token-based social authentication APIs for native mobile/desktop applications
 */
class AppSocialAuthController extends Controller
{
    public function __construct(private readonly SocialAuthService $social,
        private readonly SecurityChallengeService $challenges,
        private readonly AccountSecurity $security) {}

    use HandlesSocialiteAuth;

    /**
     * Get OAuth Redirect URL
     *
     * Get the OAuth redirect URL for the specified provider.
     * The client should open this URL in a browser to start the OAuth flow.
     *
     * @unauthenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @response 200 {
     *   "redirect_url": "https://accounts.google.com/o/oauth2/v2/auth?..."
     * }
     * @response 422 scenario="Invalid provider" {
     *   "message": "The given data was invalid.",
     *   "errors": {"provider": ["The selected provider is invalid."]}
     * }
     */
    public function redirect(string $provider): JsonResponse
    {
        $this->validateProvider($provider);

        $url = Socialite::driver($provider)
            ->stateless()
            ->redirect()
            ->getTargetUrl();

        return $this->respondOk([
            'redirect_url' => $url,
        ]);
    }

    /**
     * OAuth Callback
     *
     * Exchange the OAuth code for an access token and authenticate the user.
     * Returns a Bearer token for subsequent API requests.
     *
     * @unauthenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @bodyParam code string required The OAuth authorization code from the provider. Example: 4/0AfJohXn...
     * @bodyParam state string The state parameter for CSRF protection. Example: xyz123
     * @bodyParam device_name string Device name for the token. Example: iPhone 15 Pro
     *
     * @response 200 {
     *   "access_token": "1|abc123...",
     *   "token_type": "Bearer",
     *   "user": {"id": 1, "name": "John Doe", "email": "john@example.com"}
     * }
     * @response 403 scenario="Account inactive" {
     *   "message": "Account is inactive."
     * }
     * @response 422 scenario="Invalid provider" {
     *   "message": "The given data was invalid.",
     *   "errors": {"provider": ["The selected provider is invalid."]}
     * }
     */
    public function callback(string $provider, SocialCallbackRequest $request): JsonResponse
    {
        $this->validateProvider($provider);
        $socialUser = Socialite::driver($provider)->stateless()->user();
        $user = $this->social->login($socialUser, $provider);
        $token = $user->createToken($request->input('device_name', 'social_login'))->plainTextToken;

        return $this->respondOk(['access_token' => $token, 'token_type' => 'Bearer', 'user' => $user]);
    }

    /**
     * List Linked Accounts
     *
     * Get all social accounts linked to the authenticated user.
     *
     * @authenticated
     *
     * @response 200 {
     *   "accounts": [
     *     {"id": 1, "provider": "google", "provider_email": "john@gmail.com", "name": "John Doe", "avatar": "https://...", "created_at": "2024-01-01T00:00:00.000000Z"}
     *   ]
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     */
    public function accounts(Request $request): JsonResponse
    {
        $accounts = $request->user()->socialAccounts()
            ->select(['id', 'provider', 'provider_email', 'name', 'avatar', 'created_at'])
            ->get();

        return $this->respondOk(['accounts' => $accounts]);
    }

    /**
     * Link Social Account
     *
     * Link a new social account to the authenticated user.
     * Returns the OAuth redirect URL for the linking flow. Complete the callback
     * with the state from this URL using the same login context.
     *
     * @bodyParam current_password string Current password, mutually exclusive with challenge fields. Example: password
     * @bodyParam challenge_id string Operation-bound security challenge ID.
     * @bodyParam challenge_code string Six-digit security challenge code.
     *
     * @authenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @response 200 {
     *   "redirect_url": "https://accounts.google.com/o/oauth2/v2/auth?..."
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 422 scenario="Invalid provider" {
     *   "message": "The given data was invalid.",
     *   "errors": {"provider": ["The selected provider is invalid."]}
     * }
     */
    public function link(string $provider, SensitiveAuthRequest $request): JsonResponse
    {
        $this->validateProvider($provider);
        $state = $this->social->beginLink($request->user(), $request->attributes->get('account_context'), $provider, $request->validated());
        $url = Socialite::driver($provider)->stateless()->redirect()->getTargetUrl();
        $separator = str_contains($url, '?') ? '&' : '?';

        return $this->respondOk(['redirect_url' => $url.$separator.http_build_query(['state' => $state])]);
    }

    /**
     * Complete Link Social Account
     *
     * Complete the social account linking after OAuth callback.
     *
     * @authenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @bodyParam code string required The OAuth authorization code from the provider. Example: 4/0AfJohXn...
     *
     * @response 200 {
     *   "account": {"id": 1, "provider": "google", "provider_email": "john@gmail.com", "name": "John Doe"},
     *   "message": "Social account linked successfully."
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 422 scenario="Already linked" {
     *   "message": "This social account is already linked to your account."
     * }
     * @response 422 scenario="Linked to another user" {
     *   "message": "This social account is already linked to another user."
     * }
     */
    public function linkCallback(string $provider, LinkSocialCallbackRequest $request): JsonResponse
    {
        $this->validateProvider($provider);
        $user = $this->challenges->consumeLinkState($request->user(), $request->attributes->get('account_context'), $provider, (string) $request->input('state', ''));
        $socialUser = Socialite::driver($provider)->stateless()->user();
        $account = $this->social->link($user, $provider, $socialUser);

        return $this->respondOk(['account' => $account], 'Social account linked successfully.');
    }

    /**
     * Unlink Social Account
     *
     * Remove a linked social account after direct sensitive verification.
     * At least one enabled normal authentication method must remain.
     *
     * @bodyParam current_password string Current password, or provide challenge_id and challenge_code. Example: password
     * @bodyParam challenge_id string Operation-bound security challenge ID.
     * @bodyParam challenge_code string Six-digit security challenge code.
     *
     * @authenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @response 200 {
     *   "message": "Social account unlinked successfully."
     * }
     * @response 401 scenario="Unauthenticated" {
     *   "message": "Unauthenticated."
     * }
     * @response 404 scenario="Not found" {
     *   "message": "Social account not found."
     * }
     * @response 422 scenario="Last auth method" {
     *   "message": "Cannot unlink the last authentication method. Please set a password first."
     * }
     */
    public function unlink(string $provider, SensitiveAuthRequest $request): JsonResponse
    {
        $this->validateProvider($provider);
        $this->social->unlink($request->user(), $request->attributes->get('account_context'), $provider, $request->validated());

        return $this->respondOk(message: 'Social account unlinked successfully.');
    }
}
