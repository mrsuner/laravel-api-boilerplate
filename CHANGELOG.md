# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Account security foundation

- Add authentication-version revocation, active-account enforcement, nullable
  passwords, first-password setup, database security challenges, and atomic OTP
  consumption with hashed storage.
- Require explicit reauthenticated social linking, preserve provider ID login,
  and prevent unlinking the last enabled authentication method.
- Enforce real admin-scoped Bearer tokens and block public credential replacement
  for protected internal accounts. Generic forgot-password delivery is queued.
- Include actor/subject audit history, post-commit containment audit, and a strict
  audit entry point for identity changes.
- Breaking: existing sessions/PATs/OTPs must be replaced at migration; social
  auto-link by email is removed. See [the upgrade runbook](docs/account-security.md).


## [1.0.0] - 2026-08-30

### Added

- Initial stable release of the Laravel 13 headless API application boilerplate.
- Sanctum token and cookie authentication, password, OTP, social authentication, and email verification flows.
- Laratrust roles and permissions, internal admin APIs, audit logging, file uploads, API response envelopes, rate limiting, Scribe documentation, Docker support, and AI-assisted development configuration.
- Official GitHub Template, Git clone, and Composer `create-project` distribution paths.

[1.0.0]: https://github.com/mrsuner/laravel-api-boilerplate/releases/tag/v1.0.0
