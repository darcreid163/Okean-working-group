# Okean Workforce на обычном виртуальном хостинге Beget

Целевой адрес кабинета и API: `https://hr.okean.market`.

## Выбранная архитектура

- Node.js 24 + Express 5 — приложение API и кабинет руководителя.
- Apache Passenger — запуск Node.js приложения на виртуальном хостинге.
- MySQL 8.0 — база данных, созданная в панели Beget.
- Prisma ORM 7 + MySQL/MariaDB adapter — доступ к базе.
- HTTPS — обязательный внешний транспорт.
- Docker Compose — только локальная разработка и тестирование; на виртуальном хостинге Docker Compose не разворачивается как постоянный сервис.

Официальные инструкции Beget:
- Node.js и Passenger: https://beget.com/ru/kb/how-to/web-apps/node-js
- Docker-окружение аккаунта и ACL: https://beget.com/ru/kb/how-to/web-apps/obshhie-svedeniya-po-ustanovke-prilozhenij-virtualnoe-okruzhenie-docker
- Тарифы и технологии виртуального хостинга: https://beget.ru/ru/hosting/virtual

## 1. Проверить ОС и установить Node.js

Подключиться по SSH к аккаунту Beget, затем войти во внутреннее Docker-окружение, где устанавливаются инструменты:

```bash
ssh USER@USER.beget.tech
ssh localhost -p 222
cat /etc/os-release
uname -m
```

Для текущей конфигурации требуется 64-bit Node.js 24.15.0. В документации Beget эта версия указана для виртуальных серверов с Ubuntu 22.04; на Ubuntu 18.04 нельзя считать официальные бинарные сборки Node 24 совместимыми.

На Ubuntu 22.04:

```bash
mkdir -p ~/.local
cd ~/.local
wget https://nodejs.org/download/release/v24.15.0/node-v24.15.0-linux-x64.tar.xz
tar -xf node-v24.15.0-linux-x64.tar.xz --strip 1
rm node-v24.15.0-linux-x64.tar.xz
~/.local/bin/node --version
~/.local/bin/npm --version
```

Ожидаемая версия Node — `v24.15.0`. Убедиться, что `which node` указывает на установленный runtime.

Beget изолирует сайты через ACL. Открой доступ к каталогу `.local` для процесса веб-сервера через Файловый менеджер Beget согласно инструкции провайдера. Не делай каталог Node.js публичным через HTTP.

**Если `/etc/os-release` показывает Ubuntu 18.04 — остановиться.** Не пытаться запускать приложение на случайном старом Node runtime. Сначала запросить у Beget перенос аккаунта на хост с Ubuntu 22.04 либо согласовать поддерживаемый ими способ запуска Node 24.

## 2. Создать отдельный сайт под поддомен

В панели Beget:
1. Создать отдельный сайт `hr.okean.market`.
2. Привязать поддомен к отдельному каталогу сайта.
3. Не менять корневой каталог, DNS или конфигурацию существующего `okean.market`.
4. Включить HTTPS/выпустить сертификат для `hr.okean.market`.

Кабинет руководителя и API будут обслуживаться одним Node.js приложением: `/admin/` и `/api/*`.

## 3. Создать MySQL базу

В разделе MySQL панели Beget:
1. Создать отдельную базу данных Okean Workforce.
2. Создать отдельного пользователя с правами только на эту базу.
3. Выбрать MySQL 8.0, если эта версия доступна для аккаунта.
4. Сохранить выданные Beget имя хоста, имя базы, имя пользователя и пароль.

Не угадывать адрес сервера БД и не предполагать, что он равен `localhost`. Использовать точный hostname из панели Beget.

Prisma ORM 7 поддерживает MySQL 5.7/8.0; MySQL 8.0 предпочтительнее для нового развёртывания. Prisma использует MySQL/MariaDB connector и адаптер `@prisma/adapter-mariadb`.

## 4. Разместить сервер вне публичного каталога

Пример структуры (пути условные):

```text
/home/USER/
  .local/                  # Node runtime
  okean-workforce/
    server/                # приложение, зависимости, .env, Prisma
      src/
      public/
      prisma/
      tmp/
  HR-SITE-ROOT/
    .htaccess              # Passenger configuration for hr.okean.market
```

Загружать нужно содержимое каталога `server/` из репозитория. Не помещать `.env`, исходники и `node_modules` в публичный каталог сайта.

## 5. Настроить переменные окружения

Создать `server/.env` на хостинге. Не коммитить его в GitHub и не отправлять пароли в чат.

Минимальная конфигурация:

```dotenv
DATABASE_URL=mysql://DB_USER:URL_ENCODED_PASSWORD@DB_HOST:3306/DB_NAME
JWT_SECRET=LONG_RANDOM_SECRET_AT_LEAST_32_CHARACTERS
BOOTSTRAP_ADMIN_EMAIL=admin@okean.market
BOOTSTRAP_ADMIN_PASSWORD=LONG_RANDOM_PASSWORD_AT_LEAST_14_CHARACTERS
ORGANIZATION_NAME=Okean
CORS_ORIGIN=https://hr.okean.market
DB_CONNECTION_LIMIT=3
PORT=3000
TRUST_PROXY=0
```

Спецсимволы в имени пользователя и пароле БД должны быть URL-кодированы. Для `DATABASE_URL` использовать реальные значения из панели Beget. Примерные значения из `.env.example` не являются рабочими реквизитами.

## 6. Установить зависимости и применить миграцию

Войти в каталог приложения внутри Beget Docker-окружения:

```bash
cd ~/okean-workforce/server
npm install --include=dev --no-audit --no-fund
npm run db:generate
npm run db:migrate
npm run db:check
```

Миграция создаёт структуру MySQL. Выполнять её один раз на релизе после резервной копии. Не запускать миграции автоматически при каждом старте Passenger.

Проверить, что `npm run db:generate` и `npm run db:migrate` завершились без ошибок. Если хостинг не разрешает соединение с MySQL из Docker-окружения, остановиться и запросить у Beget точный способ подключения из CLI и web-процесса.

## 7. Настроить Passenger

Скопировать пример `server/deploy/beget/.htaccess.example` в корневой каталог отдельного сайта `hr.okean.market`. Заменить USER и пути на реальные абсолютные значения:

```apache
PassengerNodejs /home/USER/.local/bin/node
PassengerAppRoot /home/USER/okean-workforce/server
PassengerAppType node
PassengerStartupFile src/server.js
```

Проверить, что:
- `PassengerNodejs` указывает на Node 24.15.0;
- `PassengerAppRoot` — реальный абсолютный путь к каталогу server;
- `PassengerStartupFile` существует;
- файл `server/.env` читается процессом приложения;
- в `server/tmp/` создан файл `restart.txt`.

Для перезапуска после выкладки:

```bash
mkdir -p ~/okean-workforce/server/tmp
touch ~/okean-workforce/server/tmp/restart.txt
```

## 8. Проверки перед приглашением сотрудников

1. Открывается `https://hr.okean.market/api/health`.
2. Открывается `https://hr.okean.market/admin/`.
3. Кабинет может подключиться к MySQL.
4. Вход владельца работает.
5. Владелец видит только данные организации Okean.
6. Сотрудник не видит данные других сотрудников.
7. Менеджер может согласовать тестовую смену.
8. Проверено резервное копирование и восстановление базы.
9. После первого создания владельца удалить bootstrap email/password из .env и перезапустить приложение.
10. Проверить HTTPS и что HTTP перенаправляется на HTTPS.

Пока эти проверки не пройдены, реальные данные сотрудников не загружать.

## Эксплуатационные ограничения

- На виртуальном хостинге есть лимиты CPU, памяти, времени выполнения и MySQL-нагрузки. Держать пул БД небольшим (`DB_CONNECTION_LIMIT=3`) и контролировать фактические лимиты своего тарифа.
- Не использовать WebSocket; текущий API построен на обычных HTTPS запросах.
- Не хранить секреты в публичном каталоге или Git.
- Не открывать MySQL наружу без необходимости.
- Делать резервную копию перед каждой миграцией и регулярно проверять восстановление.
- До запуска реальных смен завершить invitation/password reset, отзыв сессий, офлайн-синхронизацию Android и integration/security tests.
