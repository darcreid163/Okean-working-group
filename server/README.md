# Okean Workforce — API and manager cabinet

Node.js 24 + Express 5 + Prisma ORM 7 + MySQL 8.0. The manager cabinet is served at `/admin/`. Planned production origin: `https://hr.okean.market`.

## Local development with Docker

```bash
cp .env.example .env
# Replace every placeholder with strong local-only values
docker compose up -d db
docker compose build api
docker compose run --rm api npm run db:migrate
npm run db:check
docker compose up -d api
```

Open `http://localhost:3000/admin/`. The API container runs with the same MySQL 8 schema and a bounded three-connection pool.

## Beget virtual hosting

The production target is Beget's ordinary virtual hosting, not a VPS. The app uses Passenger and the MySQL database provided by the hosting account; Docker Compose is only an optional local development environment.

1. Create a separate Beget site for `hr.okean.market`. Do not change the document root of the existing Okean.market website.
2. Confirm the hosting server runs Ubuntu 22.04 and install the 64-bit Node.js 24.15.0 runtime in the account's `.local` directory. Beget documents Node 24.15.0 on Ubuntu 22.04; Node 18/20 compatibility builds for Ubuntu 18.04 are not the target runtime for this Prisma 7 deployment.
3. Beget isolates website processes with ACL. Grant the web server the required read/execute access to the Node runtime directory as described in Beget's File Manager documentation.
4. Create a dedicated MySQL database and user in the Beget panel. Prefer MySQL 8.0. Use the exact database host shown by Beget; do not assume it is `localhost`.
5. Upload the contents of `server/` outside the public document root. Keep `.env` outside `public_html`.
6. In `.env`, set `DATABASE_URL=mysql://USER:URL_ENCODED_PASSWORD@HOST:3306/DATABASE`, a unique JWT secret, and the initial owner credentials. URL-encode special characters in credentials. Set `DB_CONNECTION_LIMIT=3`.
7. Install dependencies and generate Prisma Client in the app directory: `npm install --include=dev` then `npm run db:generate`.
8. Apply the first schema migration once: `npm run db:migrate`. Do not run migrations automatically on every Passenger restart.
9. Put the Passenger directives from [the example](./deploy/beget/.htaccess.example) in the dedicated subdomain's document root. Set the actual absolute paths returned by `which node` and `realpath`.
10. Create `server/tmp/restart.txt` after each deployment to restart the Passenger app.
11. Verify HTTPS, `/api/health`, `/admin/`, login, and database connectivity before inviting employees.
12. After the first owner account is created, remove `BOOTSTRAP_ADMIN_EMAIL` and `BOOTSTRAP_ADMIN_PASSWORD` from the environment.

Beget's official guide: https://beget.com/ru/kb/how-to/web-apps/node-js

## Beget environment checks

Run these commands over SSH, then inside Beget's Docker environment (`ssh localhost -p 222`):

```bash
cat /etc/os-release
node --version
npm --version
which node
mysql --version
```

Node.js 24.15.0 is documented for Ubuntu 22.04. If the account is still on Ubuntu 18.04, stop before deployment and ask Beget whether the account can be moved to an Ubuntu 22.04 host. Do not silently downgrade to an unsupported Node runtime.

## Roles and API

- OWNER: organization administration and audit log.
- MANAGER: manage employees, review and approve/reject submitted shifts.
- EMPLOYEE: read only their own shifts, create and submit their own shifts.

Endpoints:
- POST `/api/auth/login`
- GET `/api/me`
- GET `/api/dashboard` (OWNER/MANAGER)
- GET/POST/PATCH `/api/employees` (OWNER/MANAGER)
- GET/POST `/api/shifts`
- POST `/api/shifts/:id/submit`
- POST `/api/shifts/:id/decision` (OWNER/MANAGER)
- GET `/api/audit` (OWNER)

All employee, shift, and audit queries are scoped to the authenticated user's organization. The public API never accepts an organization ID from the client. Passwords are bcrypt-hashed, login is rate-limited, and security headers are enabled. The MySQL adapter uses a small connection pool suitable for a shared hosting database.

## Important MVP boundaries

The Android app still stores its existing journal locally and is not connected to this API. Its local entry model (hours and payment status) is not equivalent to the API's clock-in/out and approval status fields; do not enable sync until the separate mobile contract is implemented.

Before real employee data is loaded, add password reset/invitation delivery, token revocation and session management, employee self-service password change, stronger audit coverage, backup/restore drills, retention/export policy, privacy notice/consent where required, and full automated integration tests. Current dashboard uses server-local calendar boundaries; configure the company's operating timezone before payroll use. Do not treat computed shift amounts as payroll accounting until business rules and rounding are approved.
