# Account Security

Phase 1 provides shared authentication-version enforcement, nullable passwords,
operation-bound email challenges, explicit social linking, and complete login
revocation. Email changes, recovery codes, and new admin maintenance endpoints
remain planned in [the implementation plan](account-access-maintenance-plan.md).

## Authentication and revocation

Every product session records `auth_version.web` and a random login context.
Protected API requests require an active user and a matching version. A session
without a version must sign in again. Bearer authentication uses a real,
persistent Sanctum token; admin APIs additionally require an explicit `admin`
ability and the existing admin role/network checks. A wildcard token or a public
cookie never grants admin access.

Password setup/change/reset, ban, and logout-all increment the user version,
clear remember-me credentials, revoke every PAT (including admin tokens), and
invalidate login OTPs, security challenges, and password-reset tokens. The
operation's current login is also revoked. Unban does not resurrect credentials.
Issuance and revocation use the same user row lock. Revocation cannot undo a
business request that was already in progress before it committed.

`POST /api/v1/auth/account/logout-all` requires a valid login and normal CSRF /
rate-limit protection, without an additional password. Return to the normal
login flow after success. `GET /api/v1/auth/account/security` returns only
`has_password`, `email_verified`, `social_providers`, and `security_otp_enabled`.
`has_password` indicates a stored local credential, not knowledge of a historical
password by its user.

## Security challenges and first password

`POST /api/v1/auth/account/security-challenges` accepts:

| Field | Contract |
|---|---|
| `purpose` | `password_setup`, `social_link`, or `social_unlink` |
| `provider` | Required for social operations; must be an enabled provider |
| `email` / `recipient` | Prohibited; delivery uses the current verified address |

The response contains `data.challenge_id` and `data.expires_at`, never the code.
The email is queued in an encrypted job. The database stores an HMAC digest;
security challenges always use the database even when login OTP uses cache.

Sensitive mutations accept **either** `current_password` **or**
`challenge_id` plus six-digit `challenge_code`. A challenge is bound to the
user, current login context, operation, provider, and authentication version.
It expires after 10 minutes by default, allows at most five attempts, and can
be consumed once. Failed verification counters commit before returning an
error. Reissuing invalidates the previous code for that context and purpose,
but does not reset the account's verification budget.

For an account whose password is null, use
`POST /api/v1/auth/account/password` with `password`,
`password_confirmation`, `challenge_id`, and `challenge_code` issued for
`password_setup`. Existing local passwords cannot be overwritten through this
endpoint. Successful setup uses the configured password policy, revokes all
logins, writes a security event, and sends a password-change notification.

Public password authentication must be enabled for setup or password reauth.
Security email verification is independently configurable: disabling login OTP
does not disable security email for social-only users. An unverified address
must complete [email verification](email-verification.md) first.

## Social account ownership

An already linked `(provider, provider_id)` may log in normally. A previously
unlinked provider with the email of an existing account returns
`409 social_link_required`; the client must sign in to that account and start
explicit linking. Matching profile email no longer adds an authentication method.
New trusted-provider accounts have a null password and verified email.

The existing `/auth/{app,web}/social/{provider}/link` endpoint now requires
sensitive credentials in its JSON body. It returns a provider URL containing
an opaque `state`. Complete the matching `/link/callback` using the same
login, `state`, and provider `code`. Link states are single-use, expire after
10 minutes, and cannot cross users, providers, versions, or login contexts.
External provider calls occur outside the user transaction; the callback
rechecks the user snapshot under the lock before linking.

`DELETE /auth/{app,web}/social/{provider}/unlink` also requires sensitive
credentials. At least one enabled normal login method must remain. Recovery
material is not counted. If the only fallback is a password, the user must
prove that password during this operation; a legacy random hash does not count.

## Internal accounts

`boilerplate.auth.security.protected_roles` defaults to `['admin']`.
`protected_permissions` can add project-specific internal capabilities without
introducing a console framework. The predicate queries current assignments
rather than relying on cached user relations.

Public password setup/change/reset and social link/unlink reject internal
accounts. Public forgot-password returns the same generic response without
issuing an internal reset link; a token created before promotion cannot reset
an internal account. Normal product login, security status, and logout-all
remain available and do not issue admin access.

Internal credential maintenance follows the controlled offline procedure below.
Before promoting a passwordless user, establish a known local password through
an appropriate authorized procedure: the current admin login supports password
credentials only. Role mutations share the user lock with credential operations.

## Configuration, errors, and retention

| Setting | Default |
|---|---|
| `AUTH_SECURITY_OTP_ENABLED` | `true` |
| `AUTH_SECURITY_CHALLENGE_MINUTES` | `10` |
| `AUTH_SECURITY_ISSUE_MAX` | 3 issues per account per 10 minutes |
| `AUTH_SECURITY_VERIFY_MAX` | 10 attempts per account per 10 minutes |
| Per-challenge attempts | 5 |
| IP issue limiter | 10 requests per 10 minutes |
| Sensitive mutation IP/account limiter | 20 requests per 10 minutes |
| Password reset/change IP/account limiter | 10 requests per 10 minutes |

The named HTTP limiters enforce both IP and account buckets. The service's
account/challenge counters also apply to direct credential verification, so
changing IP or issuing a replacement code does not reset the budget. Login
OTP limits remain configurable through the existing auth limiter registry.

Domain failures add `error_code` to the existing message envelope:
`account_inactive` (403), `email_unverified` (403), `protected_account` (403 for
public mutation; 422 for the existing admin ban contract),
`invalid_security_credentials` (422), `security_rate_limited` (429),
`security_otp_disabled` (404), `password_already_set` (422),
`invalid_social_state` (422), `social_identity_linked` (422),
`last_authentication_method` (422), and `social_link_required` (409).
Form Request failures retain the normal 422 `errors` map; missing/revoked
logins use 401 and disabled endpoint features use 404.

The daily `auth-prune-challenges` schedule deletes OTP/challenge/state records
expired for more than 24 hours. Consumed security challenge counters remain
until pruning; do not use audit logs as an OTP store. Run Laravel's scheduler
and queue worker in deployment. Use asynchronous queues for forgot-password
response timing: the default database queue dispatches an identical job for
eligible, unknown, inactive, and protected addresses. A `sync` queue preserves
the generic response but does not provide equivalent timing isolation.

Audit payloads redact challenge/code/state/grant/retry keys. Revocation audit
runs after commit and failures cannot undo containment. `AuditLogger::logStrict`
is a foundation for future identity transfers: it requires a synchronous,
enabled audit writer using the same connection and open transaction, otherwise
it fails. No email-transfer endpoint is enabled in Phase 1.

## Existing deployments and offline internal maintenance

These instructions are an opt-in upgrade procedure, not an automatic migration
service for forked projects. Fresh installs require no historical password state.

1. Inventory normalization conflicts, login clients, assigned internal roles,
   queue/scheduler configuration, and the current schema. Back up using the
   deployment's established restore-tested procedure before schema changes.
   Do not copy secret values into the repository or support records.
2. Retain password hashes whose source cannot be established. New passwordless
   accounts use null; do not infer historical registration methods from hashes.
   The last-social-method guard requires actual password proof when relying on
   it as the remaining method. An unclassified legacy recovery case may require
   password reset when later adopting Phase 4.
3. Rehearse migrations on a disposable copy. The security migration makes
   passwords nullable, adds versions/challenge metadata, and deletes old OTPs
   and PATs. Old sessions lack a version and must sign in again. Quiesce old
   app/worker instances during the cutover; do not run mixed enforcement.
4. Verify the offline internal-maintenance procedure before disabling public
   internal reset flows. Verify email delivery, CSRF origins, both clients,
   explicit social linking, and scheduler/worker health before reopening traffic.
5. Prefer a forward fix or compatible release. Disabling a new feature does
   not make old application code compatible with null passwords. `migrate:rollback`
   refuses to restore NOT NULL while null passwords exist. Never recreate old
   tokens, randomly fill null passwords, or automatically revert confirmed identity
   data as a rollback strategy.

For an authorized offline internal credential correction:

- Verify operator authorization and the exact target user ID, request reference,
  and required action through the project's operational process. A new email
  must have separately verified ownership; do not infer identity from its address.
- Use the deployment's trusted console with terminal history/session recording
  controls. Obtain any new password through a hidden prompt, never a shell
  argument, committed script, log, or chat transcript. Follow the project's
  secret-storage/recovery policy for durable operator material.
- In one database transaction, lock the exact user row, recheck the internal
  predicate, and update only the approved fields. Use the same normalizer and
  unique-email constraint. An email change requires verified new ownership;
  password changes use Laravel hashing. Preserve roles and active status.
- Call `AccountSecurity::revokeLocked($user)` in that transaction and
  `AuditLogger::logStrict('admin.offline_credential_changed', $user, ...)` with
  non-secret operator/reference metadata. Abort the credential correction if
  strict audit fails. No public session or token is created by the procedure.
- After commit, send the appropriate notice to the captured old/new address,
  require a fresh login, verify revoked credentials fail, and retain the approved
  non-secret execution evidence. Never print the new password or recovery material.

This is an operational runbook, not a new impersonation or admin recovery API.

### Offline password correction example

Run this only inside the deployment's trusted interactive console after the
checks above. It takes the password in a hidden prompt inside a closure, so
console assignment output does not print it. Do not put real values into a
saved script. This example does not reactivate an account or change its roles.

```php
(function (): void {
    $id = readline('Exact internal user ID: ');
    $reference = readline('Approved request reference: ');
    $operator = readline('Authorized operator identifier: ');
    if ($reference === '' || $operator === '') {
        throw new RuntimeException('Operator and approval reference are required.');
    }
    $password = \Laravel\Prompts\password('New password', required: true);
    validator(['password' => $password], [
        'password' => ['required', \Illuminate\Validation\Rules\Password::defaults()],
    ])->validate();
    \Illuminate\Support\Facades\DB::transaction(function () use ($id, $reference, $operator, $password): void {
        $user = \App\Models\User::query()->lockForUpdate()->findOrFail($id);
        $security = app(\App\Services\Auth\AccountSecurity::class);
        if (! $security->isInternal($user)) {
            throw new RuntimeException('Target is not an internal account.');
        }
        $user->update(['password' => \Illuminate\Support\Facades\Hash::make($password)]);
        $security->revokeLocked($user);
        app(\App\Services\Audit\AuditLogger::class)->logStrict('admin.offline_credential_changed', $user, [
            'metadata' => compact('operator', 'reference'),
        ]);
        \Illuminate\Support\Facades\DB::afterCommit(fn () => event(new \Illuminate\Auth\Events\PasswordReset($user)));
    });
    unset($password);
    echo 'Credential updated; all existing logins revoked.'.PHP_EOL;
})();
```

Email correction uses the same locked transaction and strict evidence requirements,
with a separately verified new address, uniqueness validation, captured old/new
notification recipients, and `email_verified_at` reflecting that verification.
It is intentionally not a generic API that can bypass the public policy.
