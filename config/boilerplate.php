<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Boilerplate Features & Modules
    |--------------------------------------------------------------------------
    |
    | This configuration determines which "starter" features are active.
    | You can use this to toggle entire modules on or off when setting up
    | a new project based on this template.
    |
    */

    'modules' => [
        // Handles user registration, login, password reset, etc.
        'auth' => true,

        // Manages roles and permissions (via Laratrust)
        'permissions' => true,

        // Example: User profile management (avatar, bio, etc.)
        'profile' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | API Configuration
    |--------------------------------------------------------------------------
    */

    'api' => [
        // Whether to enforce strictly JSON responses for all API routes
        'force_json_response' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | API Response Helpers
    |--------------------------------------------------------------------------
    |
    | Defaults consumed by App\Http\Controllers\Controller response helpers
    | (respondOk, respondNotFound, respondForbidden, ...). Messages are run
    | through Laravel's translator, so adding lang/<locale>/boilerplate.php
    | with matching keys will localize them transparently.
    |
    */

    'responses' => [
        // When true and a helper is called with a null message, the matching
        // default below is used. Set false to omit the message key entirely.
        'use_defaults' => true,

        'default_messages' => [
            'ok' => 'Success.',
            'created' => 'Resource created.',
            'accepted' => 'Request accepted.',
            'bad_request' => 'Bad request.',
            'unauthorized' => 'Unauthenticated.',
            'forbidden' => 'This action is unauthorized.',
            'not_found' => 'Resource not found.',
            'method_not_allowed' => 'Method not allowed.',
            'conflict' => 'Resource conflict.',
            'unprocessable' => 'The given data was invalid.',
            'too_many_requests' => 'Too many requests.',
            'server_error' => 'Server error.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | API Exception Rendering
    |--------------------------------------------------------------------------
    |
    | Controls how framework exceptions are rendered for API requests. When
    | render_for_api is true, common exceptions (Authentication, Authorization,
    | NotFound, MethodNotAllowed, Validation, Throttle, generic Throwable) are
    | converted to a standard JSON envelope matching the response helpers.
    |
    */

    'exceptions' => [
        // Render exceptions as standardized JSON for /api/* and JSON requests.
        'render_for_api' => true,

        // When true, server errors include the exception class, file, line,
        // and message in the response payload. Useful for staging; never
        // enable in production.
        'expose_debug_in_response' => env('API_EXPOSE_DEBUG', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Configuration
    |--------------------------------------------------------------------------
    |
    | Configure authentication methods, OTP settings, and password policies.
    |
    */

    'auth' => [
        // Authentication methods toggle
        'password_auth_enabled' => true,
        'otp_auth_enabled' => true,

        'security' => [
            'otp_enabled' => (bool) env('AUTH_SECURITY_OTP_ENABLED', true),
            'challenge_minutes' => (int) env('AUTH_SECURITY_CHALLENGE_MINUTES', 10),
            'challenge_attempts' => 5,
            'issue_max' => (int) env('AUTH_SECURITY_ISSUE_MAX', 3),
            'verify_max' => (int) env('AUTH_SECURITY_VERIFY_MAX', 10),
            'protected_roles' => ['admin'],
            'protected_permissions' => [],
        ],

        // OTP settings
        'otp_length' => 6,
        'otp_expiry_minutes' => 10,
        'otp_driver' => env('OTP_DRIVER', 'database'), // 'database' or 'cache'
        'otp_cache_store' => env('OTP_CACHE_STORE'), // cache store name when using 'cache' driver (null = default)

        // Password reset settings
        'password_reset_expiry_minutes' => 60,

        // Password policy applied via Illuminate\Validation\Rules\Password.
        // Adjust per project; defaults aim at modern best-practice and can
        // be loosened for testing or legacy migrations.
        'password' => [
            'min_length' => (int) env('AUTH_PASSWORD_MIN_LENGTH', 8),
            'require_mixed_case' => (bool) env('AUTH_PASSWORD_REQUIRE_MIXED_CASE', true),
            'require_numbers' => (bool) env('AUTH_PASSWORD_REQUIRE_NUMBERS', true),
            'require_symbols' => (bool) env('AUTH_PASSWORD_REQUIRE_SYMBOLS', false),
            // Checks the password against haveibeenpwned.com — requires HTTP
            // egress, so leave disabled in tests/dev unless validating.
            'uncompromised' => (bool) env('AUTH_PASSWORD_UNCOMPROMISED', false),
        ],

        // Frontend URLs for password reset emails
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
        'password_reset_url' => env('PASSWORD_RESET_URL', '/reset-password'),

        // Socialite settings
        'socialite_enabled' => env('SOCIALITE_ENABLED', true),
        'socialite_providers' => [
            'google' => env('SOCIALITE_GOOGLE_ENABLED', false),
            'github' => env('SOCIALITE_GITHUB_ENABLED', false),
            'facebook' => env('SOCIALITE_FACEBOOK_ENABLED', false),
            'twitter' => env('SOCIALITE_TWITTER_ENABLED', false),
        ],
        'socialite_callback_url' => env('SOCIALITE_CALLBACK_URL', 'http://localhost:3000/auth/callback'),

        // Auth event notifications
        'notifications' => [
            'welcome_email_enabled' => env('AUTH_WELCOME_EMAIL_ENABLED', true),
            'login_notification_enabled' => env('AUTH_LOGIN_NOTIFICATION_ENABLED', true),
            'logout_notification_enabled' => env('AUTH_LOGOUT_NOTIFICATION_ENABLED', false),
            'password_reset_confirmation_enabled' => env('AUTH_PASSWORD_RESET_CONFIRMATION_ENABLED', true),
        ],

        // Email verification — when enabled, registration triggers a signed
        // verification email and protected flows can require verification.
        // The verify endpoint is mounted at /api/v1/auth/email/verify/{id}/{hash}.
        'email_verification' => [
            'enabled' => (bool) env('AUTH_EMAIL_VERIFICATION_ENABLED', true),
            // When true, login refuses unverified accounts with 403.
            'required_for_login' => (bool) env('AUTH_EMAIL_VERIFICATION_REQUIRED_FOR_LOGIN', false),
            'expire_minutes' => (int) env('AUTH_EMAIL_VERIFICATION_EXPIRE_MINUTES', 60),
            // Optional frontend URL the user is redirected to after a click.
            // ?status=success|failure&reason=... is appended. When null/empty,
            // the controller returns JSON instead.
            'redirect_url' => env('AUTH_EMAIL_VERIFICATION_REDIRECT_URL'),
        ],

        // Per-endpoint rate limits applied via throttle:auth-<name>.
        // Each entry is { max: int, per_minutes: int }. Setting 'enabled' to
        // false bypasses every limiter (useful in tests). Limiters are keyed
        // by the authenticated user id when present, otherwise by client IP.
        'rate_limit' => [
            'enabled' => env('AUTH_RATE_LIMIT_ENABLED', true),
            'limits' => [
                'security_issue' => ['max' => 10, 'per_minutes' => 10],
                'sensitive' => ['max' => 20, 'per_minutes' => 10],
                'password_reset' => ['max' => 10, 'per_minutes' => 10],
                'password_change' => ['max' => 10, 'per_minutes' => 10],
                'login' => ['max' => 10, 'per_minutes' => 1],
                'register' => ['max' => 5, 'per_minutes' => 1],
                'otp_issue' => ['max' => 5, 'per_minutes' => 1],
                'otp_verify' => ['max' => 10, 'per_minutes' => 1],
                'password_forgot' => ['max' => 3, 'per_minutes' => 1],
                'social' => ['max' => 10, 'per_minutes' => 1],
                'email_verify_resend' => ['max' => 6, 'per_minutes' => 1],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | RBAC (Roles & Permissions)
    |--------------------------------------------------------------------------
    |
    | Defaults consumed by Database\Seeders\RolesAndPermissionsSeeder. Edit
    | the lists for your project's domain — the seeder upserts by name, so
    | running it repeatedly is safe and additive. The default role is auto-
    | assigned to new users by the registration controllers when set.
    |
    | Permission naming follows action.resource (e.g. users.read). Each role
    | lists the permission names it should have; '*' grants every permission.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | File Uploads
    |--------------------------------------------------------------------------
    |
    | Two-phase upload model: clients POST a file to /api/v1/files and receive
    | a record with `expires_at` set in the future. The file is treated as a
    | temporary upload until it is "claimed" — typically when the file id is
    | persisted on a parent record (e.g. user.avatar_file_id). Unclaimed files
    | past their TTL are removed by `php artisan files:cleanup`, scheduled
    | hourly in routes/console.php.
    |
    | Path template tokens: {Y} year, {m} month, {d} day. Resolved at upload
    | time and prepended to the generated ULID filename.
    |
    */

    'files' => [
        'enabled' => (bool) env('FILES_ENABLED', true),

        // Filesystem disk to store uploads on (see config/filesystems.php).
        // Defaults to 'local'; switch to 's3' (or another object store) for
        // production. Visibility is set per-upload via the `visibility` flag.
        'disk' => env('FILES_DISK', 'local'),

        // Upload visibility default — 'public' or 'private'. Per-upload can
        // override via the request body. Private files require auth and only
        // the uploader can fetch them; public files are readable by any
        // authenticated client.
        'visibility' => env('FILES_DEFAULT_VISIBILITY', 'private'),

        // Sub-directory template under the disk root.
        'path_template' => env('FILES_PATH_TEMPLATE', 'uploads/{Y}/{m}'),

        // Allow uploads without an authenticated user. Anonymous uploads are
        // recorded with no uploader_id and are inaccessible via the file API
        // post-upload — server-side processes claim them by file id.
        'allow_anonymous_upload' => (bool) env('FILES_ALLOW_ANONYMOUS_UPLOAD', false),

        // Initial TTL applied to every fresh upload. Calling File::claim()
        // clears this; release() re-attaches it.
        'default_expires_after_minutes' => (int) env('FILES_DEFAULT_EXPIRES_AFTER_MINUTES', 1440),

        // Validation. Set to null to allow any mime/extension.
        'max_size_kb' => (int) env('FILES_MAX_SIZE_KB', 10240),
        'allowed_mime_types' => null,
        'allowed_extensions' => null,

        // Cleanup command settings — invoked by Schedule::command(...) hourly
        // when enabled. Disable to handle TTL eviction yourself.
        'cleanup' => [
            'enabled' => (bool) env('FILES_CLEANUP_ENABLED', true),
            'chunk_size' => (int) env('FILES_CLEANUP_CHUNK_SIZE', 100),
        ],

        // Per-mode rate limiting on the upload endpoint. Authenticated and
        // anonymous limits are tuned independently because anonymous abuse is
        // cheaper to mount. Both are keyed by user id when present, IP otherwise.
        'rate_limit' => [
            'enabled' => (bool) env('FILES_RATE_LIMIT_ENABLED', true),
            'authenticated' => [
                'max' => (int) env('FILES_RATE_LIMIT_AUTH_MAX', 60),
                'per_minutes' => (int) env('FILES_RATE_LIMIT_AUTH_PER_MINUTES', 1),
            ],
            'anonymous' => [
                'max' => (int) env('FILES_RATE_LIMIT_ANON_MAX', 5),
                'per_minutes' => (int) env('FILES_RATE_LIMIT_ANON_PER_MINUTES', 5),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Push Notifications
    |--------------------------------------------------------------------------
    |
    | Device token registry + push delivery. The user_devices table and the
    | /devices + /me/devices API are provider-agnostic. FCM ships wired out
    | of the box via App\Notifications\PushNotification; Expo/APNs values are
    | reserved in App\Enums\PushProvider so the schema never changes when you
    | add them. To wire Expo delivery, run the add-expo-push skill.
    |
    | FCM credentials are resolved by kreait/laravel-firebase from the
    | FIREBASE_CREDENTIALS env var (absolute path to the service-account
    | JSON). When `enabled` is false the device endpoints 404 and
    | PushNotification short-circuits, so the boilerplate stays bootable with
    | no Firebase project configured.
    |
    */

    'push' => [
        'enabled' => (bool) env('PUSH_ENABLED', true),

        // Default transport advertised to clients. Informational only — each
        // device row records its own provider.
        'default_provider' => env('PUSH_DEFAULT_PROVIDER', 'fcm'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit Trail
    |--------------------------------------------------------------------------
    |
    | Append-only audit log written via App\Services\Audit\AuditLogger and
    | the audit_log() helper. Optionally driven by the App\Models\Concerns\
    | Auditable trait on individual models for create/update/delete capture.
    |
    | All audit writes are best-effort — failures are logged via Laravel's
    | default logger but never bubble up to the caller, so business logic is
    | not affected by audit infrastructure problems.
    |
    */

    'audit' => [
        // Master switch. When false the service is a no-op, the trait does
        // nothing, and audit_log() returns null. The migration still runs.
        'enabled' => (bool) env('AUDIT_ENABLED', true),

        // Database connection for the audit_logs table. Null uses the
        // application's default connection. Point at a dedicated connection
        // to isolate audit writes from primary application IO.
        'connection' => env('AUDIT_DB_CONNECTION'),

        'table' => 'audit_logs',

        // When true, audit writes are dispatched via the WriteAuditLog job
        // instead of writing synchronously. Requires a running queue worker.
        'queue' => (bool) env('AUDIT_QUEUE', false),
        'queue_connection' => env('AUDIT_QUEUE_CONNECTION'),
        'queue_name' => env('AUDIT_QUEUE_NAME', 'default'),

        // When true the service captures request context (ip, user agent,
        // X-Request-Id header) from the current request and stores it on
        // each row. Disable to suppress (e.g. for privacy-sensitive flows).
        'capture_request_context' => (bool) env('AUDIT_CAPTURE_REQUEST_CONTEXT', true),

        // Keys redacted from old_values / new_values / metadata payloads
        // before persistence. Match is case-insensitive and recursive.
        'redact_keys' => [
            'current_password', 'challenge_code', 'challenge_id', 'state', 'retry_key', 'grant', 'code',
            'password',
            'password_confirmation',
            'current_password',
            'token',
            'access_token',
            'refresh_token',
            'secret',
            'authorization',
            'api_key',
        ],

        // Event name allow-list. Null = record every event. Provide an
        // array of exact event names to restrict logging (e.g. only
        // capture ['auth.login', 'auth.logout', 'users.deleted']).
        'events_allowlist' => null,

        // Periodic pruning. Rows older than `days` are deleted by the
        // `audit:prune` artisan command, scheduled daily when enabled.
        'prune' => [
            'enabled' => (bool) env('AUDIT_PRUNE_ENABLED', true),
            'days' => (int) env('AUDIT_PRUNE_DAYS', 180),
            'chunk_size' => (int) env('AUDIT_PRUNE_CHUNK_SIZE', 1000),
        ],
    ],

    'rbac' => [
        // Master switch. When false the seeder is a no-op and registration
        // does not auto-assign a role.
        'enabled' => (bool) env('RBAC_ENABLED', true),

        // Role assigned to newly registered users. Set to null to skip
        // auto-assignment.
        'default_role' => env('RBAC_DEFAULT_ROLE', 'user'),

        'permissions' => [
            ['name' => 'users.read', 'display_name' => 'View Users', 'description' => 'List and view users.'],
            ['name' => 'users.write', 'display_name' => 'Manage Users', 'description' => 'Create, update, and delete users.'],
            ['name' => 'roles.read', 'display_name' => 'View Roles', 'description' => 'List and view roles.'],
            ['name' => 'roles.write', 'display_name' => 'Manage Roles', 'description' => 'Create, update, and delete roles.'],
        ],

        'roles' => [
            [
                'name' => 'admin',
                'display_name' => 'Administrator',
                'description' => 'Full access.',
                'permissions' => ['*'],
            ],
            [
                'name' => 'user',
                'display_name' => 'User',
                'description' => 'Standard user.',
                'permissions' => [],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Internal Admin Module
    |--------------------------------------------------------------------------
    |
    | Self-contained management API mounted under /internal/admin/v1. Every
    | endpoint is protected by an IP whitelist (Tailscale CIDR by default) and
    | a Sanctum token carrying the `admin` ability. Admin identity reuses the
    | existing users table — a user is an admin when they hold the `admin`
    | Laratrust role. Set `enabled` to false to remove the routes entirely.
    |
    */

    'admin' => [
        'enabled' => env('ADMIN_ENABLED', true),

        'ip_whitelist' => [
            'enabled' => env('ADMIN_IP_WHITELIST_ENABLED', true),

            /*
             * Comma-separated list of allowed CIDRs.
             * Default: Tailscale CGNAT range (100.64.0.0/10).
             * Set to empty string to allow all IPs (not recommended for production).
             */
            'cidrs' => array_filter(
                explode(',', (string) env('ADMIN_ALLOWED_CIDRS', '100.64.0.0/10'))
            ),
        ],

        /*
         * Sanctum token ability assigned to admin sessions.
         * Used in middleware: ability:admin
         */
        'token_ability' => 'admin',

        /*
         * Admin session token lifetime in hours.
         */
        'token_ttl_hours' => env('ADMIN_TOKEN_TTL_HOURS', 8),

        /*
         * Runtime-toggleable config keys exposed by the admin config endpoint.
         * Keys are relative to the boilerplate config namespace. Only the keys
         * listed here can be read via GET /config or mutated via PUT /config —
         * never expose secrets. Changes are in-memory only (see controller).
         */
        'config_whitelist' => [
            'auth.otp_auth_enabled',
            'auth.password_auth_enabled',
            'audit.enabled',
        ],
    ],

];
