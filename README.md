# Okean Working Group — СМЕНА

Мобильное приложение работников Okean и веб-кабинет руководителя.

## Архитектура

- Android employee app: Capacitor 7, application ID `com.okean.smena`.
- Backend: Node.js 24 + Express 5 + Prisma ORM 7.
- Database: MySQL 8.0 (Beget virtual hosting).
- Manager cabinet: `https://<your-host>/admin/` (served by backend).
- API: `/api/*`; roles OWNER, MANAGER, EMPLOYEE.
- Shift workflow: DRAFT → SUBMITTED → APPROVED / REJECTED.
- CI: Android APK workflow and Backend checks workflow.

## Deployment target\n\n- Hosting: Beget ordinary virtual hosting (Passenger + MySQL), subdomain `hr.okean.market`.\n- Deployment runbook: [docs/BEGET-DEPLOYMENT.md](docs/BEGET-DEPLOYMENT.md).\n- Mobile sync contract: [docs/MOBILE-SYNC-CONTRACT.md](docs/MOBILE-SYNC-CONTRACT.md).\n\n## Backend quick start

```bash
cd server
cp .env.example .env
# Replace all placeholder secrets before starting
docker compose up -d --build
```

Open `http://localhost:8080/admin/`. The initial OWNER account is created once from BOOTSTRAP_ADMIN_EMAIL and BOOTSTRAP_ADMIN_PASSWORD. Remove bootstrap credentials after the first successful startup. See [server/README.md](server/README.md) for deployment and API details.

**Do not expose PostgreSQL or port 8080 directly to the public internet.** Deploy behind HTTPS reverse proxy, set an exact CORS_ORIGIN, configure firewall and encrypted backups. Do not commit .env, production data, keystores or credentials.

## Android build

```bash
npm install
npm run android:add
cd android
./gradlew assembleDebug
```

Use the same release keystore for every published update. Never change `com.okean.smena`. Signing setup is documented in [SECURITY.md](SECURITY.md).

## Current delivery status

The first server/cabinet slice is implemented on the feature branch. The Android app still operates as its original local-first journal and is **not yet connected to this API**. Mobile login, secure Android token storage, offline sync queue, conflict handling and end-to-end tests are required before employees can use the shared workspace. The backend is deployable but has not been deployed to a live Okean host.

See [HR platform roadmap](docs/HR-PLATFORM-ROADMAP.md) for the next implementation gates.
