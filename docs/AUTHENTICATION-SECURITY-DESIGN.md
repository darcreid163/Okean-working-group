# Okean Workforce — authentication and security design

Status: schema v3, password/token primitives, atomic rate limiter, first-OWNER provisioning, invitation acceptance, session lifecycle, centralized baseline `AccessPolicy`, and tenant-scoped repository primitives are implemented. `AuthModule` exposes organization-scoped login, refresh, logout, logout-all and current-profile REST routes. Login/refresh use database-backed keyed rate limits; protected routes derive tenant identity only from the validated bearer token. The department repository now enforces organization scope for reads, lists, inserts, updates and deletes; WordPress/MySQL CI validates two-tenant read/write isolation. Session authentication now distinguishes an invalid/expired bearer token (401) from a database/session-store failure (503), and logout does not misreport a storage failure as an authentication failure. Business endpoints, service-level role wiring, initial invitation session issuance and protected operator provisioning remain unexposed.

## 1. Security objectives

- Workforce identities are separate from WordPress users and WooCommerce customers.
- Every authenticated request is scoped to exactly one organization.
- A user cannot choose or override the organization scope through request payloads after authentication.
- No default organization, owner, employee, password, API key, or session is created on plugin activation.
- No long-lived bearer credential is stored in Android application preferences or browser localStorage.
- Passwords, invitation tokens, reset tokens, access tokens, and refresh tokens are never written to logs or audit metadata.
- All authenticated traffic requires HTTPS.

## 2. Identity and sign-in

The current user key is unique on (organization_id, email), not globally. Therefore email-only sign-in is forbidden.

Initial sign-in request:
- organization_slug
- email
- password
- optional device_label (untrusted display metadata only)

The server resolves the organization by normalized slug, then resolves the normalized email within that organization. It checks organization status, user status, password hash, and account token_version. The organization identifier is established by the server and bound to the resulting session.

Use the same generic authentication failure response for unknown organization, unknown email, wrong password, disabled organization, and disabled account. Do not reveal whether an organization or email exists. Apply throttling before expensive password verification and use a dummy password hash for unknown-account paths to reduce timing differences.

Normalize email consistently (trim and lowercase) before storage and lookup. Validate and normalize organization slugs on creation; never accept an organization ID from the unauthenticated client as a substitute for the slug.

## 3. Password handling

Implemented primitive: `Okean\\Workforce\\Security\\PasswordHasher` uses Argon2id when supported by PHP and otherwise `PASSWORD_DEFAULT`. It rejects passwords shorter than 12 bytes and enforces a byte limit (1024 for Argon2id, 72 for the bcrypt fallback) so input is never silently truncated. `verify()` and `needs_rehash()` wrap PHP's password APIs. The login endpoint verifies the password and rehashes it after successful authentication when the runtime's preferred algorithm has changed.

- Use PHP password_hash() with Argon2id when supported by the PHP runtime; otherwise use PASSWORD_DEFAULT. The implemented helper enforces a maximum input size to avoid silent bcrypt truncation.
- Verify with password_verify(); rehash with password_needs_rehash() after successful authentication when needed.
- Never implement custom password hashing or reversible password encryption.
- Enforce a documented minimum length and a generous maximum input length; do not silently truncate.
- Do not require arbitrary periodic password changes.
- Password reset tokens are random, single-use, stored only as a cryptographic hash, and expire. A reset invalidates existing sessions by incrementing token_version and revoking session rows.
- Password reset responses must not disclose whether the account exists.

## 4. Sessions and token lifecycle

Implemented services: `Okean\\Workforce\\Security\\Token` issues 256-bit random opaque values and returns a SHA-256 hash for persistence. `Okean\\Workforce\\Security\\SessionService` creates sessions with 15-minute access tokens, 30-day refresh idle expiry and 90-day absolute session lifetime; stores only token hashes; validates access tokens against the active organization, user and token_version; rotates access and refresh tokens transactionally; retains consumed refresh-token hashes through the absolute session expiry; detects consumed refresh-token reuse and revokes the whole session family; supports current-session logout and logout-all with token_version increment. Raw tokens are returned only to the caller once and are never logged. `Modules/Security/AuthModule.php` now exposes the session lifecycle through REST routes; the invitation acceptance service is not yet exposed or coupled to initial session issuance.

Use opaque random credentials generated with a cryptographically secure random source (at least 32 random bytes per token). Store only SHA-256 hashes of tokens in the database; compare hashes using constant-time comparison where applicable. Keep consumed refresh-token hashes in the session ledger until the session's absolute expiry, even after their idle expiry, so replay detection remains possible for the entire family lifetime.

Implemented server-side defaults (not client-controlled):
- Access token lifetime: 15 minutes.
- Refresh token idle lifetime: 30 days.
- Refresh token absolute session lifetime: 90 days.
- One current refresh token per session; rotate on every successful refresh.

Each session belongs to exactly one organization and user and records:
- session ID and refresh-token family ID;
- user ID and organization ID;
- access-token hash and expiry;
- refresh-token hash, expiry and rotation metadata;
- token_version snapshot;
- created_at, last_used_at, revoked_at;
- optional non-sensitive device label and hashed client metadata.

Refresh rotation is implemented transactionally:
1. Lock and load the session row.
2. Validate the current refresh-token ledger record, expiry, revocation state, user status, organization status and token_version.
3. Mark the previous access token revoked and previous refresh token consumed; replace both current hashes and advance idle expiry without exceeding the absolute expiry.
4. Store the new token hashes in the session ledger and commit before returning new credentials. Each refresh-token ledger entry is retained until the family's absolute expiry; the session row separately enforces the shorter idle expiry.

If a previously rotated refresh token is presented again, the implemented service revokes the entire token family and records a security audit event. Logout revokes the current session. Logout-all revokes every session for the organization/user pair, marks their ledger tokens revoked and increments token_version. Password reset, account disablement and role/security changes still need to call the same revocation primitive as part of their future workflows.

Do not use JWT unless a later measured requirement justifies it. Opaque tokens make revocation and tenant scoping simpler for this first-party system.

## 5. First organization and OWNER provisioning

Plugin activation must never create a default tenant or owner.

Implemented internal primitives:
- `Okean\\Workforce\\Security\\FirstOwnerProvisioner::create()` creates an organization, a Workforce OWNER in `invited` state, a one-time invitation hash (48-hour expiry), and an audit event in one database transaction. It creates no WordPress user and stores no raw invitation token.
- `Okean\\Workforce\\Security\\InvitationAcceptor::accept()` locks and validates a pending invitation, sets the initial password hash, activates the invited Workforce identity, consumes the token, retires other pending invitations for that identity and records an audit event in one transaction. A consumed token cannot be replayed.

The provisioning primitive remains internal only. Invitation acceptance is also internal and is not exposed until secure invitation delivery and initial session issuance can be completed safely. The authentication/session lifecycle is exposed through `AuthModule`. Integration assertions cover pending state, token-hash match, activation, password verification, consumed state, replay rejection, audit records, duplicate-slug rejection and the REST login/refresh/logout/logout-all/me flow.

Initial provisioning is a deliberate administrator action on the WordPress site:
- Require an authenticated WordPress administrator with manage_options capability and a valid nonce, or provide an equivalent WP-CLI command restricted to trusted server operators.
- Create the organization and a Workforce OWNER identity in Workforce-owned tables only. Do not create a WordPress user.
- Do not accept or generate a default password.
- Generate a cryptographically random, single-use invitation token; store only its hash and expiry.
- Send the invitation URL to the intended owner through the configured mail transport. The raw token must not be stored in options, logs, audit events, or displayed again after dispatch.
- The owner sets their own password through the invitation acceptance flow.
- Invitation acceptance atomically consumes the token, activates the owner, sets the password hash and records the audit event. The session service now exists, but invitation acceptance does not yet create the initial session; that integration must be completed before the flow is exposed to users.
- Expired or consumed invitations cannot be reused. Resend creates a new token and invalidates the previous one.

The provisioning action must be idempotency-protected to prevent accidental duplicate organizations or multiple initial owners. Any exceptional owner recovery must be an explicit, audited administrator operation.

## 6. Proposed API surface

Base namespace: /wp-json/okean-workforce/v1/

Public, rate-limited:
- POST /auth/login (implemented; organization slug + email + password; generic failures and keyed throttling)
- POST /auth/refresh (implemented; rotates tokens and throttles per IP/token)
- POST /auth/invitations/accept (not yet registered; internal acceptance service only)
- POST /auth/password/forgot
- POST /auth/password/reset
- GET /health (existing minimal endpoint)

Authenticated:
- POST /auth/logout (implemented; current bearer session)
- POST /auth/logout-all (implemented; all sessions for the authenticated identity)
- GET /auth/me (implemented; server-derived user and organization profile)
- POST /auth/password/change

All authenticated endpoints derive organization_id and user_id from the validated session, never from client-supplied body or query parameters. Authorization checks organization status, user status, token_version, session revocation and the required permission on every request.

Authentication endpoints use stable machine-readable error codes and safe human-readable messages. Login failures intentionally share one response across unknown organization, unknown email, wrong password and inactive identities. Never return SQL errors, stack traces, token hashes, password hashes, or internal identifiers that are not needed by the client.

## 7. Tenant isolation and authorization

- Every repository query for tenant-owned data must include organization_id from the authenticated principal.
- Never trust organization_id, role, user_id, or permission claims supplied by the client.
- A manager cannot access another organization by changing a URL, query parameter, object ID, or request body.
- Baseline role and tenant decisions are centralized in `Okean\\Workforce\\Security\\AccessPolicy`; business services must call it before repository operations. No business controller should implement ad-hoc role comparisons.
- `Okean\\Workforce\\Database\\TenantScopedRepository` binds every query to the organization ID from the validated principal. Its insert/update field allowlist rejects caller-supplied `organization_id` and protected identifiers. The first concrete implementation is `DepartmentRepository`.
- Integration tests verify tenant A can read its own department while tenant B cannot read, list, update or delete it; an attempted `organization_id` override is rejected.
- Session lookup clears and checks the database error state before treating an absent row as an invalid token. Storage errors fail closed as service unavailable (503), while missing/expired/revoked tokens remain authentication failures (401).
- Role values in `AccessPolicy` intentionally use the lowercase values persisted in `owf_users` (`owner`, `manager`, `employee`).
- Use deny-by-default authorization.
- Add integration tests with at least two organizations and overlapping resource IDs. Verify cross-tenant read, update, delete, export, and guessed-ID attempts all fail without leaking data.
- Audit security-sensitive actions with actor, organization, event key, subject reference, timestamp and privacy-preserving metadata.

## 8. Rate limiting and abuse controls

Implemented: login is throttled by keyed per-IP and per-organization/email buckets; refresh is throttled by keyed per-IP and per-token buckets. Future invitation acceptance, forgot-password and reset-password endpoints must receive equivalent throttling before exposure. Combine per-IP and per-account/workspace buckets using keyed hashes rather than storing raw IP/email in rate-limit records. Use atomic database updates or a reliable shared cache implementation; do not assume per-process memory is sufficient on a multi-worker host.

Implemented primitive: `Okean\\Workforce\\Security\\RateLimitKey::derive()` creates a scope-separated HMAC-SHA-256 bucket identifier using the WordPress `auth` salt. It normalizes input, rejects invalid scopes/empty or oversized identifiers, and fails closed if the WordPress salt is unavailable. The raw IP/email is not returned or persisted by this helper. The database-backed atomic counter/window/expiry service and endpoint integration remain outstanding.

Implemented service: `Okean\\Workforce\\Security\\RateLimiter::consume()` uses the `owf_auth_attempts` table and a single MySQL `INSERT ... ON DUPLICATE KEY UPDATE` to atomically increment a bucket, roll expired windows, and set a bounded block period. It returns an allow/deny decision, attempt count and retry delay. Database failures throw; authentication callers must fail closed. A bounded cleanup method removes only expired rate-limit rows, and a daily maintenance module schedules it; deactivation clears the scheduled event without deleting Workforce data. WordPress/MySQL integration assertions cover the threshold, active block, stored keyed identifier, block expiry and expired-row cleanup. Endpoint integration and policy tuning remain outstanding.

Return generic throttling errors with Retry-After where appropriate. Avoid permanent account lockout that allows an attacker to deny service to a victim. Add bounded exponential delays and alert/audit repeated abuse.

## 9. Android and manager cabinet storage

Android:
- Keep access and refresh credentials in Android Keystore-backed secure storage through a maintained Capacitor-compatible native implementation.
- Never place tokens in localStorage, ordinary Preferences, logs, analytics, crash reports, or exported backups.
- Clear local credentials on logout and handle refresh reuse/revocation by returning to sign-in.
- Keep offline business data separate from credentials; local offline access must not imply server authorization.

Manager cabinet:
- Do not store bearer tokens in localStorage.
- Prefer Secure, HttpOnly, SameSite cookies for browser sessions, with CSRF protection for state-changing requests, or a backend-for-frontend that keeps tokens server-side.
- Restrict CORS to explicitly configured cabinet origins; never use wildcard origins with credentials.

## 10. Required additive schema before implementation

Keep migrations additive and versioned. Proposed new Workforce-owned tables:
- owf_sessions: session and token-family state, token hashes, expiry and revocation.
- owf_invitations: organization/user/email/role invitation state, token hash, expiry, consumed_at and inviter.
- owf_password_resets: user/session scope, token hash, expiry and consumed_at.
- owf_auth_attempts (or an equivalent proven shared rate-limit store): keyed bucket, window start, attempt count and expiry.

Add indexes for token-hash lookup, family revocation, organization/user session listing, invitation expiry, and rate-limit bucket lookup. Store only token hashes. Do not add foreign keys until the migration and supported MySQL/MariaDB matrix has been verified; enforce tenant and referential constraints in repositories/services and tests.

## 11. Implementation and acceptance gates

1. Confirm the WordPress + MySQL integration workflow runs successfully against the current PR head.
2. Add additive schema migration and fresh-install/upgrade tests.
3. Implement secure token and password primitives with unit tests.
4. Implement protected invitation/first-owner provisioning entry point and secure delivery; acceptance service and single-use replay test are implemented, but expiry/transport/API integration remain to be tested.
5. Implement login and auth REST endpoints, connect invitation acceptance to initial session issuance, and implement /me.
6. Add rate-limit tests and generic error/timing review.
7. Implemented baseline `AccessPolicy` tests and two-tenant department repository read/write isolation tests. Extend this suite to each business resource and add service-level role enforcement before exposing endpoints.
8. Add Android secure token storage and cabinet cookie/CSRF design before client authentication is enabled.
9. Run staging acceptance on a disposable environment before any production installation.

## 12. Explicit non-goals for this stage

- No live Okean.market installation or database changes.
- No employee self-registration.
- No default OWNER credentials.
- No WordPress employee accounts.
- No shifts, payroll, approvals, rates or payouts.
- No Android sync implementation.
- No automatic role elevation or client-selected organization switching within an authenticated session.
