# Okean Workforce — architecture and delivery plan

## Product boundary

One Okean organization workspace with three roles: OWNER, MANAGER, EMPLOYEE. The Android app is the employee client; the browser cabinet is the manager/owner client. PostgreSQL is the source of truth. The device may keep a local draft queue, but server-confirmed shift status and pay calculations are authoritative.

## Initial backend slice

- Organization-scoped users and employee profiles.
- bcrypt password hashes; short-lived JWT access tokens.
- OWNER/MANAGER/EMPLOYEE role checks.
- Shift draft → submitted → approved/rejected lifecycle.
- Hourly-rate snapshot per shift; integer kopecks only.
- Organization-scoped API queries and audit events.
- Browser manager cabinet: overview, pending approvals, shift list, employee list, owner audit view.
- Docker Compose deployment with PostgreSQL volume and Prisma migration.

## Required next iterations before production

1. Authentication hardening: invitation links, password reset/change, refresh/session revocation, MFA for owners/managers, login/device audit.
2. Mobile integration: sign-in screen, secure token storage using Android Keystore, offline outbox with idempotency keys, conflict resolution, sync status, server-side shift submission.
3. Workforce operations: work locations, schedules, attendance clock-in/out, breaks, overtime, absence/leave, attachments, manager assignment.
4. Pay rules: company-approved rounding, overtime/night/weekend multipliers, effective-dated rate history, correction workflow, exports for payroll.
5. Cabinet: filters/date ranges, employee profile, schedule planner, reports/export, bulk review, permissions UI, audit search.
6. Operations: HTTPS reverse proxy, backups and restore tests, monitoring/alerts, DB migrations in CI, integration tests, rate limiting for all write endpoints, privacy/data retention policies.
7. Release: deploy staging, run two-account isolation tests, validate real employee flows, approve data processing documentation, then production.

## Non-negotiable invariants

- No client-supplied organization ID is trusted.
- Every query and mutation must be scoped by authenticated organization.
- Employees can access only their own employee record and shifts.
- Managers cannot create owners or view other organizations.
- Approved shift data is immutable to employees; corrections require an audited manager workflow.
- Secrets, database files, keystores and production data never enter Git.
- The mobile app must not report a shift as synced until the server confirms it.
