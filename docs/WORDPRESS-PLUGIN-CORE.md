# Okean Workforce Server — foundation 0.6.0

## Purpose

This document describes the WordPress-plugin foundation, additive authentication storage and the internal invitation/session lifecycle services. It does not claim that Workforce is ready for production or that the plugin has been installed on Okean.market.

## Repository location

`wordpress-plugin/okean-workforce/`

The directory is a standard installable WordPress plugin. It can later be packaged as a ZIP without including the Android application or the legacy Node.js prototype.

## Runtime requirements

- WordPress 6.5 or later.
- PHP 8.1 or later.
- MySQL/MariaDB supported by the active WordPress installation.
- HTTPS for all authenticated mobile and cabinet API traffic.

## Core composition

- `okean-workforce.php`: plugin header, constants, activation/deactivation hooks and bootstrap.
- `includes/Autoloader.php`: isolated Okean Workforce namespace loader.
- `Contracts/ModuleInterface.php`: contract for independently developed modules.
- `Core/ModuleRegistry.php`: duplicate-safe, idempotent module registration.
- `Core/Plugin.php`: composition root and `owf_register_modules` extension point.
- `Database/Schema.php`: versioned schema installation using WordPress dbDelta.
- `Modules/System/HealthModule.php`: minimal public health endpoint.
- `Modules/Security/RateLimitMaintenanceModule.php`: daily bounded cleanup of expired authentication rate-limit buckets; its scheduled event is cleared on deactivation.
- `Modules/Security/AuthModule.php`: organization-scoped REST login, refresh rotation, current-session logout, logout-all and current-profile endpoints; login and refresh are rate-limited.
- `Security/InvitationAcceptor.php`: transactional one-time invitation acceptance and activation of the invited Workforce identity.
- `Security/SessionService.php`: opaque-token session issue/validation, refresh rotation, consumed-refresh replay detection with family revocation, logout and logout-all.
- `Security/AccessPolicy.php`: centralized deny-by-default baseline for organization, user and role access; role values match the lowercase values persisted in Workforce identities.
- `Database/TenantScopedRepository.php`: mandatory organization-scoped read/write base; tenant identity comes only from the validated principal and caller-supplied tenant fields are rejected.
- `Database/DepartmentRepository.php`: first concrete tenant-scoped repository for department rows; business endpoints are not exposed yet.
- `uninstall.php`: deliberately retains data.

Extension modules implement `Okean\\Workforce\\Contracts\\ModuleInterface` and are supplied through the `owf_register_modules` filter. Module registration must not run schema migrations on ordinary front-end requests.

## Workforce-owned tables

Names are derived from the active WordPress table prefix; the examples below use `wp_`.

| Table | Purpose |
|---|---|
| `wp_owf_organizations` | Organization workspaces |
| `wp_owf_users` | Workforce identities, roles and password hashes |
| `wp_owf_departments` | Organization departments |
| `wp_owf_audit_events` | Append-oriented security/business audit events |
| `wp_owf_sessions` | Current opaque access/refresh token hashes, session family and revocation state |
| `wp_owf_session_tokens` | Historical token hashes, including consumed refresh tokens retained through absolute session expiry, for replay detection |
| `wp_owf_invitations` | One-time owner/employee invitation token hashes and expiry |
| `wp_owf_password_resets` | One-time password reset token hashes and expiry |
| `wp_owf_auth_attempts` | Hashed rate-limit buckets; no raw email or IP stored |

Schema version 2 adds the four authentication tables; version 3 adds the session-token history ledger. Both are additive dbDelta changes and do not drop or rewrite earlier Workforce tables. Tokens are represented in storage by hashes, never raw credentials. The session-token ledger retains consumed refresh-token hashes through the session's absolute expiry so a later replay can be detected and the whole token family revoked. Session records are scoped to organization and user. The rate-limit table stores keyed bucket hashes rather than raw account or network identifiers.

The schema intentionally does not create foreign keys in dbDelta migrations. Referential integrity and organization scoping must be enforced by repository/service layers and verified with integration tests before business endpoints are exposed.

The users table has a unique key on (organization_id, email). Authentication must therefore include an organization/workspace identifier; email alone is not globally unique.

No organization, owner, employee, or password is seeded during activation. The authentication and first-owner provisioning design is documented in [AUTHENTICATION-SECURITY-DESIGN.md](AUTHENTICATION-SECURITY-DESIGN.md). Never ship a default password.

## API foundation

- Namespace: `okean-workforce/v1`.
- Health: `GET /wp-json/okean-workforce/v1/health`.
- Public authentication: `POST /auth/login` (organization slug + email + password) and `POST /auth/refresh`.
- Bearer-authenticated: `POST /auth/logout`, `POST /auth/logout-all`, `GET /auth/me`.
- Login and refresh apply keyed per-IP/per-identity or per-token rate limits. Protected routes derive tenant identity only from a validated opaque access token.
- Health response contains only service status, product name and API/plugin versions. It does not expose database, PHP, WordPress, host or configuration details.

## Data safety

- Activation creates/updates only Workforce-owned tables.
- Deactivation does not delete data.
- Uninstall does not delete data.
- No existing WordPress, WooCommerce, Elementor, Woodmart or customer tables are altered.
- No employee WordPress administrator accounts are created.
- No production credentials or personal data belong in Git.

## Current implementation boundary

Implemented:
- plugin bootstrap and namespace autoloading;
- module contract, registry and extension hook;
- minimal public health endpoint;
- version-1 organization/user/department/audit schema;
- version-2 additive authentication storage schema (sessions, invitations, password resets and hashed rate-limit buckets);
- version-3 session-token history ledger for refresh-token replay detection;
- cryptographically secure opaque token generation and SHA-256 token hashing;
- scope-separated HMAC-SHA-256 rate-limit bucket identifiers derived from the WordPress auth salt;
- atomic MySQL rate-limit counter/window/block service with fail-closed storage errors and bounded expired-row cleanup;
- daily scheduled cleanup module for expired authentication rate-limit buckets, without touching business/session/audit data;
- internal transactional first-OWNER provisioning primitive that creates an organization, invited Workforce OWNER, hashed invitation and audit event together; it is not exposed to users or operators yet;
- transactional invitation acceptance that locks the invitation, verifies expiry/state, sets the initial password hash, activates the invited identity, consumes the token, retires other pending invitations and writes an audit event; consumed-token replay is rejected;
- transactional session service that issues opaque access/refresh tokens, stores only token hashes, validates access tokens against active user/organization and token_version, rotates both tokens, retains consumed refresh-token hashes through absolute session expiry, and revokes a session family on replay;
- single-session logout and all-session revocation with token_version increment, token-ledger revocation and audit events;
- password hashing/verification with Argon2id where available and explicit input-length bounds to prevent silent bcrypt truncation;
- version-gated schema upgrades on admin/REST initialization, protected by a short-lived atomic option lock; ordinary public front-end page views do not run dbDelta;
- non-destructive lifecycle behavior;
- database-free module registry, schema-version/table-prefix, plugin bootstrap/health/auth route registration, token/password/rate-limit primitive tests and centralized role/tenant policy tests;
- WordPress + MySQL integration assertions for all nine Workforce tables, v1-to-v3 additive upgrade, REST route registration, no WordPress employee account seeding, deactivation preservation, rate-limit threshold/block-expiry/cleanup behavior, first-OWNER provisioning, one-time invitation acceptance, session issue/validation/rotation/replay/logout/logout-all behavior, REST authentication flows, and two-tenant department repository read/list/update/delete isolation including rejection of caller-supplied organization_id.

Not implemented:
- administrator-protected entry point and secure invitation delivery for first organization/OWNER provisioning;
- public invitation acceptance endpoint with atomic initial-session issuance;
- password reset/change endpoints and corresponding session revocation workflow;
- endpoint-level permission middleware and business-service authorization wiring; the centralized baseline policy exists but is not yet attached to business routes;
- tenant-scoped repository base and department repository are implemented; broader resource repositories and complete role-aware business CRUD isolation tests remain outstanding;
- employee/departments management endpoints;
- shifts, approval, rates, accruals or payouts;
- manager cabinet;
- Android API client, secure token storage and offline synchronization;
- staging deployment or production installation.

## Next engineering gate

1. Extend the tenant repository pattern to additional business resources, keeping organization scope mandatory in every SQL read/write.
2. Add service-layer role enforcement to business operations and verify OWNER/MANAGER/EMPLOYEE boundaries without inventing unapproved payroll or shift rules.
3. Implement protected first-OWNER provisioning, invitation delivery and invitation acceptance with initial-session issuance.
4. Implement password reset/change and account/session revocation workflows.
5. Add employee/department REST endpoints only after repository and permission integration tests pass.
6. Complete Android Keystore token storage and manager-cabinet cookie/CSRF handling before enabling client sign-in.
7. Pass staging acceptance on a disposable environment.
