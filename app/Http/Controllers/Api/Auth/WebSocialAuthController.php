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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

/**
 * @group Web Authentication - Social
 *
 * Cookie-based social authentication APIs for Single Page Applications (SPA)
 */
class WebSocialAuthController extends Controller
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
    public function redirect(string $provider, Request $request): JsonResponse
    {
        $this->validateProvider($provider);
        $state = $this->issueSocialState($request, $provider, 'login');

        $url = Socialite::driver($provider)
            ->stateless()
            ->redirect()
            ->getTargetUrl();

        return $this->respondOk([
            'redirect_url' => $this->appendStateToUrl($url, $state),
        ]);
    }

    /**
     * OAuth Callback
     *
     * Exchange the OAuth code for a session and authenticate the user.
     * Establishes a session cookie for subsequent requests.
     *
     * @unauthenticated
     *
     * @urlParam provider string required The OAuth provider name. Example: google
     *
     * @bodyParam code string required The OAuth authorization code from the provider. Example: 4/0AfJohXn...
     * @bodyParam state string The state parameter for CSRF protection. Example: xyz123
     *
     * @response 200 {
     *   "user": {"id": 1, "name": "John Doe", "email": "john@example.com"},
     *   "message": "Logged in successfully."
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
        $this->validateSocialState($request, $provider, 'login');
        $socialUser = Socialite::driver($provider)->stateless()->user();
        $user = $this->social->login($socialUser, $provider);
        $this->security->loginWeb($user, $request->session());

        return $this->respondOk(['user' => $user], 'Logged in successfully.');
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

    private function issueSocialState(Request $request, string $provider, string $purpose): string
    {
        $state = Str::random(40);

        $request->session()->put($this->socialStateKey($provider, $purpose), $state);

        return $state;
    }

    private function validateSocialState(Request $request, string $provider, string $purpose): void
    {
        $state = $request->input('state');
        $expected = $request->session()->pull($this->socialStateKey($provider, $purpose));

        if (! is_string($state) || $state === '' || ! is_string($expected) || ! hash_equals($expected, $state)) {
            throw ValidationException::withMessages([
                'state' => ['Invalid social authentication state.'],
            ]);
        }
    }

    private function socialStateKey(string $provider, string $purpose): string
    {
        return "auth.web.social.{$purpose}.{$provider}.state";
    }

    private function appendStateToUrl(string $url, string $state): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query(['state' => $state]);
    }
}
