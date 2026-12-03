# Okean СМЕНА — backend + manager cabinet

Node.js 22 + Express 5 + PostgreSQL 17 + Prisma 6. The manager cabinet is served at `/admin/`. Planned production origin: `https://hr.okean.market`.

## Run locally

```bash
cp .env.example .env
# Replace every placeholder, especially passwords and JWT_SECRET
docker compose up -d --build
```

Open `http://localhost:8080/admin/`. The owner is created on first start only when BOOTSTRAP_ADMIN_EMAIL and BOOTSTRAP_ADMIN_PASSWORD are set. Remove those bootstrap variables from the deployment after the owner has been created.

## Roles

- OWNER: full organization access and audit log.
- MANAGER: manage employees, review and approve/reject submitted shifts.
- EMPLOYEE: read only their own shifts, create and submit their own shifts.

All employee, shift, and audit queries are scoped to the authenticated user's organization. The public API never accepts an organization ID from the client. The server snapshots the employee hourly rate into each shift and calculates amount in integer kopecks.

## API

- POST `/api/auth/login`
- GET `/api/me`
- GET `/api/dashboard` (OWNER/MANAGER)
- GET/POST/PATCH `/api/employees` (OWNER/MANAGER)
- GET/POST `/api/shifts`
- POST `/api/shifts/:id/submit`
- POST `/api/shifts/:id/decision` (OWNER/MANAGER)
- GET `/api/audit` (OWNER)

Authentication uses short-lived (8h) JWT bearer tokens. Passwords are bcrypt-hashed. Login is rate-limited; security headers are enabled. Do not expose port 8080 directly to the internet: put it behind HTTPS reverse proxy, set `CORS_ORIGIN=https://hr.okean.market`, configure trusted proxy only when applicable, use strong secrets, firewall PostgreSQL, and enable encrypted off-site backups.

## Beget deployment

The current Docker Compose + PostgreSQL profile is intended for a Beget VPS/VDS. Beget virtual hosting has a different Node.js/Passenger deployment model and cannot be assumed to run this Docker Compose stack or PostgreSQL container. Review [Beget deployment preparation](../docs/BEGET-DEPLOYMENT.md) and confirm the exact Beget service type before deploying or changing DNS.

## Important MVP boundaries

This is a deployable first backend slice, not yet a production HR/payroll platform. The Android app still stores its existing journal locally and is not connected to this API. Its local entry model (hours and payment status) is not equivalent to the API's clock-in/out and approval status fields; do not enable sync until the separate mobile contract is implemented. See [mobile sync contract](../docs/MOBILE-SYNC-CONTRACT.md).

Before real employee data is loaded, add password reset/invitation delivery, token revocation and session management, employee self-service password change, stronger audit coverage, backup/restore drills, retention/export policy, privacy notice/consent where required, and full automated integration tests. Current dashboard uses server-local calendar boundaries; configure server timezone to the company's operating timezone before payroll use. Do not treat computed shift amounts as payroll accounting until business rules and rounding are approved.
