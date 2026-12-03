# Okean Workforce — СМЕНА

Мобильное приложение работников Okean и модульная система управления персоналом.

## Основная архитектура

**Утверждена владельцем проекта 2026-12-03:** Okean Workforce Server — отдельный WordPress-плагин на существующем сайте `okean.market`. Плагин предоставляет собственный REST API, таблицы MySQL, авторизацию, роли, бизнес-логику, аудит и синхронизацию Android.

- Сервер: отдельный WordPress-плагин **Okean Workforce Server**.
- Код плагина: [wordpress-plugin/okean-workforce](wordpress-plugin/okean-workforce/).
- API namespace: `/wp-json/okean-workforce/v1/`.
- Кабинет руководителя: отдельный **Okean Workforce Cabinet**, работающий через API.
- Android: **СМЕНА**, Capacitor 7, application ID `com.okean.smena`.
- Хранилище: собственные таблицы Workforce в MySQL; не использовать таблицы WooCommerce/WordPress как хранилище смен.
- Транспорт: HTTPS.
- Развитие: дополнительные функции реализуются отдельными модулями плагина.

Полная архитектура: [docs/WORKFORCE-ARCHITECTURE.md](docs/WORKFORCE-ARCHITECTURE.md).
Реализация ядра: [docs/WORDPRESS-PLUGIN-CORE.md](docs/WORDPRESS-PLUGIN-CORE.md).

## Принципы

- Не вмешиваться в существующую работу магазина Okean.market.
- Не использовать WordPress Admin аккаунты или WooCommerce customer accounts для сотрудников.
- Изоляция данных по организации и роли на каждом API endpoint.
- Разделять согласование смены (`review_status`) и оплату (`payment_status`).
- Поддерживать локальную работу Android без сети, идемпотентную синхронизацию и разрешение конфликтов.
- Не зависеть от WP AI Admin, внешних AI-моделей и платных API.
- Не устанавливать на production до staging-проверок, резервного копирования и проверки восстановления.

## Существующий Node.js прототип

Ранее подготовленный Node.js/Express + Prisma + MySQL backend и Beget Passenger deployment plan сохранены как технический прототип/референс. После утверждения архитектуры 2026-12-03 этот вариант не является основной production-архитектурой. Не развёртывать его на production и не удалять без отдельного решения.

## Android build

```bash
npm install
npm run android:add
cd android
./gradlew assembleDebug
```

Для опубликованных обновлений сохранять application ID `com.okean.smena` и одну и ту же release signing key. Подробности подписания — в [SECURITY.md](SECURITY.md).

## Текущий статус

- Создана первая основа WordPress-плагина: bootstrap, module registry, схема собственных таблиц и health endpoint.
- Реализован только foundation 0.1.0; авторизация, сотрудники, смены, кабинет и синхронизация ещё не готовы.
- Android-приложение пока остаётся локальным журналом.
- Плагин не установлен на production; сайт `okean.market` не изменялся.
- Node.js backend не развернут и оставлен как прототип.
- Перед реальными сотрудниками обязательны WordPress/MySQL integration tests, staging, проверки ролей/изоляции, резервного копирования и восстановления.

## Исторические материалы

- [Старая инструкция Beget/Passenger для Node.js прототипа](docs/BEGET-DEPLOYMENT.md).
- [Предыдущий контракт Android ↔ Node.js API](docs/MOBILE-SYNC-CONTRACT.md) обновляется под WordPress REST API.
