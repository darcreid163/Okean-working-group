# Контракт синхронизации Android ↔ Okean Workforce Server

> Этот документ фиксирует фактическую модель существующего мобильного журнала и требования к будущей интеграции с WordPress REST API. Синхронизация пока не реализована.

## Текущий локальный формат

Клиент — Capacitor 7; локальное хранилище использует ключ `smena.v1`.

Существующие поля записи:
`id`, `date`, `cat`, `hours`, `rate`, `amount`, `st`, `note`, `createdAt`; для переходов состояния могут добавляться `paidAt` и `doneAt`.

Существующий журнал является учётом смен/заработка, а не табелем с точными отметками начала и окончания работы. Нельзя автоматически выводить `started_at` и `ended_at` из значения `hours`.

Существующие статусы `planned/done/paid` не являются статусами согласования руководителем.

## Целевой сервер

- WordPress plugin: Okean Workforce Server.
- API base: `/wp-json/okean-workforce/v1/`.
- API versioning обязателен.
- Все защищённые маршруты используют собственную Workforce authentication и permission services, не WordPress cookies для мобильных сотрудников.
- Все запросы ограничиваются организацией и текущим Workforce user на сервере.

## Доменная модель

Для каждой рабочей записи разделить:
- дату: `work_date`;
- длительность: `duration_minutes`;
- категорию: `category`;
- заметку: `note`;
- согласование: `review_status` (draft/submitted/approved/rejected);
- оплату: `payment_status` (planned/accrued/paid);
- серверный снимок ставки и суммы в целых копейках;
- client-generated ID и server ID;
- серверную версию записи / `updated_at`.

Правила ручной ставки и суммы, изменение ставки задним числом, категории и начисления необходимо отдельно согласовать. Клиент не является источником истины для серверной ставки, итоговой суммы или выплаты.

## Offline-first и идемпотентность

1. Локальный ввод немедленно сохраняется на устройстве даже без сети.
2. Каждое изменение помещается в устойчивую outbox очередь с уникальным mutation ID.
3. Серверный push endpoint идемпотентен: повтор того же mutation ID не создаёт вторую запись.
4. После подтверждения клиент сохраняет server ID и версию/updated_at.
5. Pull endpoint получает изменения после курсора и возвращает только разрешённые записи текущего пользователя и организации.
6. Конфликты версий не перезаписываются молча.
7. Ошибка сети не удаляет локальные записи и не блокирует ввод новых данных.
8. Выход или переключение пользователя не удаляет неотправленные данные; перед переключением требуется безопасное разделение локальных пространств учётных записей.

## Android security

- Не хранить access/refresh tokens в обычном localStorage.
- Использовать Android Keystore через проверенный Capacitor secure-storage plugin.
- Access token короткоживущий.
- Refresh token допускается только при наличии rotation, reuse detection, revocation и session/device management на сервере.
- При logout отзывать серверную сессию и очищать секреты на устройстве, сохраняя несинхронизированные записи.
- Не писать токены, пароли и персональные данные в логи.

## Минимальный будущий API surface

- `POST /auth/login`
- `POST /auth/refresh`
- `POST /auth/logout`
- `GET /me`
- `POST /sync/push`
- `GET /sync/pull?cursor=...`

Это предварительный список, не реализованные endpoints. Request/response schemas, pagination limits, conflict format, token TTL and error envelope должны быть утверждены перед реализацией.

## Acceptance tests

- Offline create/edit → reconnect → one server record only.
- Same mutation ID submitted repeatedly → same result, no duplicate.
- Two devices edit same record → explicit conflict, no silent overwrite.
- Employee A cannot read Employee B data.
- User from organization A cannot access organization B data even when IDs are guessed.
- Revoked/expired session cannot push or pull.
- Logout/account switch does not expose previous user's local queue.
- Server rejection never deletes local source data.
