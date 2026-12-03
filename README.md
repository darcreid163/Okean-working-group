# Okean Workforce — СМЕНА

Мобильное приложение работников Okean и веб-кабинет руководителя.

## Архитектура

- Android employee app: Capacitor 7, application ID `com.okean.smena`.
- Backend: Node.js 24 + Express 5 + Prisma ORM 7.
- Database: MySQL 8.0 (целевой вариант для Beget virtual hosting).
- Manager cabinet: `https://hr.okean.market/admin/`.
- API: `https://hr.okean.market/api/*`; roles OWNER, MANAGER, EMPLOYEE.
- Shift workflow: DRAFT → SUBMITTED → APPROVED / REJECTED.

## Размещение

- Hosting: обычный виртуальный хостинг Beget (Passenger + MySQL).
- Subdomain: `hr.okean.market`.
- Развёртывание: [docs/BEGET-DEPLOYMENT.md](docs/BEGET-DEPLOYMENT.md).
- Контракт будущей мобильной синхронизации: [docs/MOBILE-SYNC-CONTRACT.md](docs/MOBILE-SYNC-CONTRACT.md).

## Локальная разработка backend

Подробные команды и профиль Docker + MySQL: [server/README.md](server/README.md).

```bash
cd server
cp .env.example .env
# Replace local-only placeholders and secrets
docker compose up -d db
docker compose build api
docker compose run --rm api npm run db:migrate
docker compose up -d api
```

Open `http://localhost:3000/admin/`.

**Важно:** Docker Compose предназначен для локальной разработки. На виртуальном хостинге Beget используется Passenger и MySQL, предоставленный панелью. Не открывать базу данных публично и не менять document root существующего `okean.market`.

## Android build

```bash
npm install
npm run android:add
cd android
./gradlew assembleDebug
```

Для всех опубликованных обновлений сохранять одну и ту же release-подпись и application ID `com.okean.smena`. Подробности подписания — в [SECURITY.md](SECURITY.md).

## Текущий статус

- Первый backend и кабинет руководителя добавлены в feature branch.
- Код адаптирован под MySQL/Passenger для обычного виртуального хостинга Beget.
- CI дополнен проверкой реальной MySQL 8 миграции и соединения.
- Android-приложение пока остаётся локальным журналом: мобильный вход и синхронизация с API ещё не реализованы.
- Сервер ещё не развернут на живом аккаунте Beget.
- Перед реальными сотрудниками обязательны staging, интеграционные тесты, проверка ролей/изоляции, резервного копирования и восстановления.

Следующие этапы — [HR platform roadmap](docs/HR-PLATFORM-ROADMAP.md).
