# Okean Workforce — roadmap реализации

## Актуальный статус на 2026-12-03

Основная реализация ведётся в ветке `feature/wordpress-workforce-core`, PR #2 остаётся Draft и направлен в `feature/smena-android-foundation`.

Уже реализовано в foundation:
- отдельный плагин Okean Workforce Server, модульная загрузка и health API;
- схема MySQL v3 с девятью собственными таблицами;
- безопасные примитивы токенов, хеширование паролей, rate-limit ключи и атомарный rate limiter с очисткой просроченных записей;
- транзакционное создание организации и первого OWNER в состоянии invited;
- внутренний сервис одноразового принятия приглашения: проверка срока и состояния, установка пароля, активация пользователя, consume токена, аудит и отклонение повторного использования;
- тесты для схемы, rate limiter, первого OWNER, истёкшего приглашения и повторного использования токена.

Пока не реализовано и не открыто наружу:
- защищённая административная операция создания первой организации и отправка приглашения по email;
- REST endpoint принятия приглашения и создание сессии;
- login/refresh/logout, ротация refresh token и обнаружение replay;
- middleware аутентификации, роли и межорганизационная изоляция;
- бизнес-модули смен, начислений и выплат;
- кабинет руководителя и подключение Android к API.

**CI остаётся блокирующим пунктом.** Последний наблюдаемый workflow run #98 завершился с `failure`; GitHub API через подключённую интеграцию не вернул jobs/logs, поэтому конкретная ошибка не установлена. CI нельзя считать пройденным. Плагин не установлен на production, `okean.market` не изменялся.

Следующий этап после восстановления достоверной проверки CI: session lifecycle service (issue/access validation/refresh rotation/replay revocation/logout), затем auth endpoints и tenant isolation. Не подключать мобильное приложение к API до прохождения этих проверок.

## Принятая архитектура

С 2026-12-03 основной production-вариант — отдельный WordPress-плагин **Okean Workforce Server** на существующем `okean.market`. Он предоставляет versioned REST API, собственные таблицы MySQL, собственную модель сотрудников и авторизации, разграничение доступа, бизнес-правила и аудит.

Android-приложение **СМЕНА** — employee client. Кабинет руководителя — отдельный интерфейс через Workforce API. Дополнительные функции подключаются самостоятельными модулями плагина.

Подробная спецификация: [WORKFORCE-ARCHITECTURE.md](WORKFORCE-ARCHITECTURE.md).
Текущее ядро: [WORDPRESS-PLUGIN-CORE.md](WORDPRESS-PLUGIN-CORE.md).

## Уже создано — foundation 0.1.0

- Стандартный installable WordPress plugin scaffold.
- Изолированный PHP namespace autoloader.
- Plugin composition root.
- Module interface, duplicate-safe registry, extension filter.
- Versioned dbDelta schema для организаций, Workforce users, подразделений и аудита.
- Небольшой публичный health endpoint без конфигурационных данных.
- Безопасная деактивация и uninstall без удаления данных.
- PHP syntax checks и database-free module registry test.

## Очередность следующих этапов

### Этап 1 — стабилизация ядра
1. Запустить PHP lint и registry tests в CI.
2. Добавить WordPress integration test environment (WordPress + MySQL).
3. Проверить активацию на пустой БД, повторную активацию и schema upgrade.
4. Проверить prefix isolation, multisite decision, plugin lifecycle и отсутствие destructive queries.
5. Зафиксировать API error envelope, request validation и versioning rules.

### Этап 2 — идентификация и доступ
1. Согласовать способ выбора организации/workspace при входе.
2. Реализовать приглашения сотрудников и безопасное создание первого OWNER.
3. Реализовать login/logout, password reset/change.
4. Реализовать access tokens, refresh rotation, reuse detection, session/device revocation.
5. Внедрить rate limiting, audit events, generic auth errors и tenant-scoped permission services.
6. Добавить автоматические тесты OWNER/MANAGER/EMPLOYEE и межорганизационной изоляции.

### Этап 3 — оргструктура
1. Организации и подразделения.
2. Профили сотрудников и назначение руководителей.
3. Приглашение, блокировка, увольнение и восстановление доступа.
4. Аудит всех чувствительных изменений.

### Этап 4 — смены и начисления
1. Сохранить фактическую семантику текущего Android журнала.
2. Разделить review status и payment status.
3. Утвердить правила ставок, ручных корректировок, округления и расчёта.
4. Реализовать смены, отправку на проверку и решение руководителя.
5. Реализовать начисления и выплаты отдельными сущностями и журналом корректировок.

### Этап 5 — кабинет руководителя
1. Авторизация руководителя без доступа к WordPress Admin.
2. Сводка и очередь согласований.
3. Сотрудники, подразделения, график и календарь.
4. Начисления, выплаты, отчёты и экспорт.
5. Аудит и управление ролями в пределах разрешений.

### Этап 6 — Android и синхронизация
1. Согласовать окончательный API контракт.
2. Добавить вход в Android и безопасное хранилище на Android Keystore.
3. Реализовать offline outbox с idempotency keys.
4. Реализовать cursor-based pull и tenant scoping.
5. Реализовать conflict resolution и безопасный logout/account switch.
6. Провести end-to-end offline/online тесты.

### Этап 7 — эксплуатация и выпуск
1. Staging-копия сайта, отдельные тестовые таблицы и тестовые учётные записи.
2. Проверки backup/restore, обновления и rollback.
3. Нагрузочные тесты с лимитами shared hosting.
4. Проверка HTTPS, CORS, rate limits, privacy/data retention.
5. Двухаккаунтные и multi-tenant security tests.
6. Приёмка владельцем проекта; только затем production установка.

## Непересматриваемые инварианты

- Никакой клиентский organization_id не считается доверенным.
- Каждый запрос и изменение ограничиваются организацией текущего пользователя.
- EMPLOYEE получает только собственный профиль, смены и финансовые записи.
- MANAGER не может создавать OWNER и не может читать другие организации.
- Изменения подтверждённых смен и начислений идут через аудируемый correction workflow.
- Деньги хранятся целыми копейками (integer minor units), не float.
- Клиент не может назначить себе ставку или подтвердить собственную выплату.
- Пароли, токены, ключи подписи, персональные и production данные не попадают в Git.
- Приложение не показывает статус «синхронизировано», пока сервер не подтвердил запись.

## Статус Node.js прототипа

Ранее созданный Node.js/Express + Prisma backend и Passenger runbook сохранены для справки. Они не являются текущей production-архитектурой и не должны развёртываться как основной сервер без отдельного решения владельца проекта.
