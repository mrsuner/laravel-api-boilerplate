# Documentation Index

Per-feature docs for the Laravel API Boilerplate. Start with the area you're touching; each doc is self-contained and links to related modules where relevant.

## Authentication

| Doc | Covers |
|---|---|
| [account-security.md](account-security.md) | Session/token revocation, security challenges, password setup, explicit linking, internal-account policy and upgrade runbook |
| [authentication.md](authentication.md) | High-level overview, dual app/web routes, password auth flows, security model |
| [otp.md](otp.md) | Email-based one-time passwords, database vs cache driver |
| [social-auth.md](social-auth.md) | OAuth (Google / GitHub / Facebook / Twitter), account linking |
| [email-verification.md](email-verification.md) | Signed-URL verification, resend, login enforcement, OTP auto-verify |
| [password-policy.md](password-policy.md) | `Password::defaults()` chain composed from config |

## API Surface

| Doc | Covers |
|---|---|
| [api-responses.md](api-responses.md) | Base controller helpers (`respondOk`, `respondNotFound`, …) and the global exception → JSON envelope renderer |
| [rate-limiting.md](rate-limiting.md) | Per-endpoint named throttles for the auth surface |
| [rbac.md](rbac.md) | Roles and permissions via Laratrust — middleware, default-role assignment, seeder |
| [files.md](files.md) | File uploads with TTL — two-phase upload, claim/release, hourly cleanup |
| [push-notifications.md](push-notifications.md) | Device-token registry — idempotent token-keyed registration with ownership transfer, FCM out of the box, Expo opt-in skill |

## Cross-Cutting

| Doc | Covers |
|---|---|
| [notifications.md](notifications.md) | Auth event listeners (welcome / login / logout / reset) and customizing email templates |
| [audit.md](audit.md) | Append-only audit log — `audit_log()` helper, Auditable trait, retention prune |
| [docker.md](docker.md) | Dockerised stack — services, dev compose, multi-arch build/push, prod deploy flow |

## Implementation Plans

Plans describe planned work and acceptance criteria; accepted design decisions do not imply shipped behavior or implementation authorization.

| Doc | Status and scope |
|---|---|
| [account-access-maintenance-plan.md](account-access-maintenance-plan.md) | Phase 0–1 implemented and verified; Phase 2–4 pending — email changes, minimal admin maintenance, and opt-in recovery codes; assisted recovery excluded |

## Devlog

| Doc | Covers |
|---|---|
| [devlog/2026-05-10-boilerplate-roadmap.md](devlog/2026-05-10-boilerplate-roadmap.md) | Feature roadmap memo — what's planned, configurability requirements, prioritization |

## Conventions

- **Configurability first.** Every feature exposes its knobs through `config/boilerplate.php` with matching env vars in `.env.example`. If you can't toggle it from config, treat that as a bug.
- **Standard response envelope.** Both intentional responses and thrown exceptions go through the [API responses module](api-responses.md). Don't construct raw `response()->json([...], $code)` for errors — use the helpers or throw, so the shape stays consistent.
- **Owner-scoped reads live under `/me/*`.** Each owned-resource collection (e.g. `/me/files`) is served by a controller in `App\Http\Controllers\Api\Me\` extending `Me\Controller`. Mutation endpoints stay on the canonical resource controller; `Me\*` is read-only and always scoped to `$request->user()`. This keeps ownership boundaries explicit in the URL and prevents accidental cross-user reads.
- **Tests live alongside features.** Look for `tests/Feature/<Area>/...` matching each doc above. Tests are the canonical source of truth for behavior.
- **Boilerplate, not blueprint.** These features are starting points. Edit them — the controllers, mailables, Blade views, and config defaults are all expected to be customized per project.
