# Domain Monitor

Self-hosted сервис мониторинга доменных имён: проверка занятости через реальные RDAP/WHOIS-источники, DNS-записи, контроль дат окончания регистрации, история изменений, watchlist, Domain Discovery и админ-панель.

Стек: **PHP 8.3 + Python 3.12 + SQLite + Nginx + Docker Compose**. Внешние CDN не используются, интерфейс работает полностью локально.

---

## Возможности

- Проверка домена в реальном времени: RDAP, для зон без RDAP — WHOIS (порт 43).
- Поддержка `.com`, `.net`, `.org`, `.dev`, `.ru` из коробки; новые TLD добавляются в админке.
- Раздельное хранение даты окончания регистрации, удаления и redemption-периода.
- Статусы: свободен, занят, скоро истекает, истёк, неизвестно, ошибка.
- DNS-записи: A, AAAA, CNAME, MX, NS, TXT, SOA, CAA.
- История проверок и история изменений полей (срок, статус, registrar, NS и т.д.).
- Watchlist (избранные домены) с заметками.
- Страница «Скоро истекают» с фильтрами по TLD, регистратору, датам, статусу и фильтром «Только с датой окончания» по умолчанию.
- **Автоматические ленты истекающих доменов**: worker по расписанию скачивает публичные списки (WhoisFreaks expired/dropped CSV), добавляет новые домены в мониторинг и ставит часть в очередь немедленной проверки.
- **Модуль «Незанятые домены» (`/available`)**: фоновый перебор 3-, 4- и 5-символьных имён в выбранной зоне без повторов (аффинная перестановка), быстрый DNS-поиск (A/NXDOMAIN) с автоматическим подтверждением через RDAP и перепроверкой ошибок.
- Дашборд со статистикой, мини-карточкой радара коротких доменов, графиком проверок за 14 дней и ближайшими сроками.
- Фоновый worker с двумя независимыми параллельными циклами (мониторинг + радар коротких доменов), per-host rate limit RDAP и повторами с backoff.
- Domain Discovery: Tranco Top 1M, Majestic Million, произвольный HTTP(S)-список.
- Админ-панель: TLD, источники, задания Discovery, очередь, ошибки, настройки, watchlist, аудит.
- Внутренний Python API закрыт токеном и не публикуется наружу.
- CSRF, rate limiting, валидация, защита от SSRF, экранирование вывода, security headers.

---

## Архитектура

```
Браузер
  │  HTTP :8097
  ▼
Nginx (unprivileged, :8080 внутри контейнера)
  │  FastCGI
  ▼
PHP-FPM 8.3 ──────────────► SQLite (/data/domain_monitor.sqlite)
  │  HTTP + X-Internal-Token
  ▼
Python API (FastAPI, :8000, только внутренняя сеть)
  │
  ├─ RDAP / WHOIS / DNS
  └─ запись результатов в SQLite

Python Worker (отдельный контейнер, 2 параллельных цикла)
  ├─ Цикл мониторинга:
  │   ├─ автоматические ленты (expiring_feeds)
  │   ├─ плановые проверки доменов (per-host RDAP / WHOIS)
  │   ├─ очередь check_queue и Discovery-задания
  │   └─ heartbeat в settings
  └─ Цикл радара коротких доменов:
      ├─ перебор 3–5 символьных имён (DNS / RDAP)
      ├─ перепроверка DNS-ошибок (status='unknown')
      └─ RDAP-подтверждение кандидатов (приоритет у running-скана)
```

- PHP отвечает за UI, сессии, CSRF, API для браузера и админку.
- Python API выполняет проверку и сохраняет результат. PHP и worker используют один и тот же код сохранения, поэтому история и DNS не расходятся.
- Worker не публикует порты и работает в той же Docker-сети.
- Данные лежат в named volume `domain_monitor_data`, переживают перезапуски и пересборку.

---

## Быстрый запуск

Требования: Docker 24+ и Docker Compose v2.

```bash
git clone <repo> domain-monitor
cd domain-monitor
cp .env.example .env
```

Сгенерируйте секреты и пропишите их в `.env`:

```bash
# внутренний токен
openssl rand -hex 32

# хеш пароля администратора
docker run --rm php:8.3-cli php -r "echo password_hash('ВАШ_ПАРОЛЬ', PASSWORD_DEFAULT), PHP_EOL;"
```

В `.env` обязательно задайте:

```dotenv
APP_PORT=8097
APP_URL=http://192.168.0.103:8097
ADMIN_USER=admin
ADMIN_PASSWORD_HASH=$2y$...
INTERNAL_API_TOKEN=<длинная случайная строка>
```

Запуск:

```bash
docker compose up -d --build
docker compose ps
```

Откройте `http://<IP-сервера>:8097`.

Проверка состояния:

```bash
curl -fsS http://127.0.0.1:8097/health
docker compose logs -f --tail=100 php worker nginx
```

Остановка:

```bash
docker compose down
```

Остановка **с удалением данных**:

```bash
docker compose down -v
```

---

## Домен и HTTPS (production)

Сервис можно опубликовать на домене через системный nginx хоста (reverse-proxy на контейнер, порт `8097`). В примере используется `domain.ae0.ru`.

1. **DNS.** A-запись домена должна указывать на публичный IP сервера:

   ```text
   domain.ae0.ru.  A  <публичный-IP>
   ```

2. **Vhost хостового nginx** — `/etc/nginx/sites-available/domain.ae0.ru.conf`:

   ```nginx
   server {
       listen 443 ssl http2;
       listen [::]:443 ssl http2;
       server_name domain.ae0.ru;

       ssl_certificate /etc/letsencrypt/live/domain.ae0.ru/fullchain.pem;
       ssl_certificate_key /etc/letsencrypt/live/domain.ae0.ru/privkey.pem;
       include /etc/letsencrypt/options-ssl-nginx.conf;
       ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

       add_header Strict-Transport-Security "max-age=31536000" always;

       location / {
           proxy_pass http://127.0.0.1:8097;
           proxy_http_version 1.1;
           proxy_set_header Host $host;
           proxy_set_header X-Real-IP $remote_addr;
           proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
           proxy_set_header X-Forwarded-Proto $scheme;
       }
   }
   ```

   Включение:

   ```bash
   sudo ln -s /etc/nginx/sites-available/domain.ae0.ru.conf /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   ```

   HTTP→HTTPS-редирект уже выполняет `00-default-redirect.conf` (он же отдаёт ACME-challenge из `/var/www/html`).

3. **Сертификат Let's Encrypt** (webroot, без правки чужих сайтов):

   ```bash
   sudo certbot certonly --webroot -w /var/www/html \
     -d domain.ae0.ru --non-interactive --agree-tos \
     --deploy-hook 'systemctl reload nginx'
   ```

   Продление выполняет `certbot.timer`; хук `reload-nginx.sh` в `/etc/letsencrypt/renewal-hooks/deploy/` перезагружает nginx после обновления. Проверка:

   ```bash
   sudo certbot renew --cert-name domain.ae0.ru --dry-run --no-random-sleep-on-renew
   ```

4. **Реальный IP клиента.** Контейнерный nginx доверяет заголовку `X-Real-IP` от хостового прокси (`set_real_ip_from` для docker-сетей в `docker/nginx/default.conf`), поэтому rate-limit и аудит используют IP клиента, а не docker-gateway.

5. В `.env` укажите `APP_URL=https://domain.ae0.ru` (используется в документации/ссылках).

---

## Переменные окружения

| Переменная | Назначение | По умолчанию |
|---|---|---|
| `APP_PORT` | Публичный порт Nginx на хосте | `8097` |
| `APP_URL` | Публичный URL (для документации/ссылок) | `http://127.0.0.1:8097` |
| `APP_DEBUG` | Подробные ошибки PHP | `0` |
| `APP_TIMEZONE` | Часовой пояс PHP | `Europe/Moscow` |
| `DB_PATH` | Путь к SQLite внутри контейнера | `/data/domain_monitor.sqlite` |
| `SESSION_PATH` | Каталог PHP-сессий | `/data/sessions` |
| `ADMIN_USER` | Логин администратора | `admin` |
| `ADMIN_PASSWORD_HASH` | `password_hash()` от пароля | — |
| `INTERNAL_API_TOKEN` | Токен PHP ↔ Python API | — |
| `PYTHON_API_URL` | Адрес Python API | `http://python-api:8000` |
| `SUPPORTED_TLDS` | Начальный список зон | `com,net,org,ru,dev` |
| `HTTP_TIMEOUT_SECONDS` | Таймаут HTTP-запросов | `15` |
| `RDAP_MIN_INTERVAL_SECONDS` | Минимальный интервал RDAP | `1.0` |
| `WHOIS_MIN_INTERVAL_SECONDS` | Минимальный интервал WHOIS | `2.0` |
| `DNS_RESOLVERS` | DNS-резолверы через запятую | `1.1.1.1,8.8.8.8` |
| `WORKER_POLL_SECONDS` | Опрос очереди worker-ом | `20` |
| `WORKER_BATCH_SIZE` | Размер пакета проверок | `3` |
| `DISCOVERY_DEFAULT_LIMIT` | Лимит Discovery по умолчанию | `1000` |
| `DISCOVERY_CHECK_LIMIT` | Немедленных проверок после Discovery | `20` |

Интервалы мониторинга и лимиты также меняются в **Админка → Настройки** и хранятся в SQLite.

---

## Интервалы мониторинга

По умолчанию:

| Осталось до окончания | Интервал |
|---|---|
| больше 90 дней | 7 дней |
| 30–90 дней | 2 дня |
| 7–30 дней | 1 день |
| меньше 7 дней | 6 часов |
| истёк | 2 дня |
| свободен | 7 дней |
| неизвестно | 12 часов |
| ошибка | backoff от 15 минут, максимум 5 попыток |

Все значения настраиваются в админке.

---

## API

Публичный JSON API (для браузера, с CSRF для POST):

| Метод | Путь | Описание |
|---|---|---|
| `POST` | `/api/domain/check` | Проверить домен. JSON `{"domain":"example.com"}` или form-data |
| `GET` | `/api/domain/{domain}` | Данные домена из БД |
| `GET` | `/api/domains` | Список доменов, фильтры `q`, `tld`, `status`, `page` |
| `GET` | `/api/domains/expiring` | Истекающие, фильтры `days`, `min_days`, `max_days`, `tld` |
| `GET` | `/api/domain/{domain}/history` | История проверок и изменений |
| `GET` | `/api/domain/{domain}/dns` | DNS-записи |
| `POST` | `/api/domain/{domain}/refresh` | Принудительная проверка |
| `GET` | `/api/stats` | Агрегированная статистика |
| `GET` | `/api/sources` | Источники |
| `GET` | `/api/settings` | Публичные настройки |
| `POST` | `/api/watchlist/{domain}` | Добавить в watchlist |
| `DELETE` | `/api/watchlist/{domain}` | Удалить из watchlist |
| `GET` | `/api/available/status` | Прогресс и счётчики скана коротких доменов (`tld`, `length`) |
| `GET` | `/api/available/results` | Список найденных коротких доменов (`tld`, `length`, `status`, `confidence`, `q`, `page`) |
| `POST` | `/api/available/start` | Запуск/возобновление сканирования коротких доменов (требуется админ/токен) |
| `POST` | `/api/available/control` | Пауза, продолжение или перезапуск сканирования (`pause`, `resume`, `restart`) |

Формат ответа:

```json
{"ok": true, "data": { }}
```

Ошибка:

```json
{"ok": false, "error": {"code": "validation_error", "message": "..."}}
```

POST-запросы требуют CSRF-токен (`X-CSRF-Token` или поле `_csrf`), если вызываются из браузера. Внутренний Python API (`/v1/check`, `/health`) доступен только из Docker-сети и защищён `X-Internal-Token`.

---

## Domain Discovery

Discovery **не является** полным списком всех регистрируемых/истекающих доменов интернета. RDAP/WHOIS умеют отвечать только по конкретному домену и не отдают глобальный список. Сервис загружает публичные списки кандидатов и проверяет их:

- **Tranco Top 1M** — включён по умолчанию, ZIP `rank,domain`.
- **Majestic Million** — выключен по умолчанию, CSV.
- **Custom domain list** — любой публичный HTTP(S) URL: plain text или CSV.

Ограничения:

- URL проверяется на SSRF: запрещены localhost, частные и служебные IP.
- Размер ответа ограничен.
- Домены фильтруются по включённым TLD.
- Немедленно проверяется только `check_limit` кандидатов; остальные попадают в мониторинг и проверяются worker-ом порциями.
- Соблюдаются rate limit RDAP/WHOIS.

---

## Автоматические ленты и Незанятые домены

### Автоматические ленты истекающих доменов (`expiring_feeds`)
- В миграции `003_short_scans_and_feeds.sql` добавлены ленты WhoisFreaks: `expired-domains` (включена по умолчанию, интервал 360 мин, лимит 2000) и `dropped-domains` (выключена по умолчанию).
- Worker сам скачивает списки по расписанию, фильтрует домены по включённым TLD, добавляет новые в `domains` (`monitored = 1`) и ставит часть в `check_queue`. Управление расписанием и ручной запуск — в **Админка → Discovery**.

### Незанятые короткие домены (`/available`)
- Перебирает все буквенные комбинации длиной 3, 4 или 5 символов (`26^3 = 17 576`, `26^4 = 456 976`, `26^5 = 11 881 376`) с помощью аффинной перестановки `(53 * position + offset) mod 26^length`.
- В быстром `dns`-режиме выполняется A-запрос (`NXDOMAIN` → кандидат, `NOERROR` → занят, таймаут/ошибка → `unknown` с последующей перепроверкой).
- Кандидаты автоматически подтверждаются через RDAP реестра (с приоритетом активного сканирования); по умолчанию в UI показываются только домены, подтверждённые RDAP.

---

## Безопасность

- Пароль администратора хранится только как `password_hash`.
- Сессии: `HttpOnly`, `SameSite=Lax`, strict mode, хранение в volume.
- CSRF-токены для всех изменяющих форм.
- Rate limit на проверки, API и попытки входа (SQLite).
- Валидация доменов, TLD, URL, дат и числовых настроек.
- Все SQL-запросы параметризованы.
- Вывод экранируется через `htmlspecialchars`.
- SSRF-защита для Discovery и HTTP-запросов: только публичные адреса.
- Security headers и CSP в Nginx.
- Внутренний Python API не опубликован на хост.
- Контейнеры работают от непривилегированного пользователя UID/GID 1000.

Для публикации в интернет рекомендуется поставить перед сервисом HTTPS-прокси (Caddy/Traefik/Nginx) и включить `SESSION_SECURE=1`.

---

## Обновление

```bash
cd domain-monitor
git pull            # или замените файлы проекта
docker compose up -d --build
docker compose ps
```

Миграции применяются автоматически при старте PHP-контейнера (`app/bin/migrate.php`). Данные в volume сохраняются.

---

## Резервное копирование

```bash
docker compose exec php sh -c 'sqlite3 /data/domain_monitor.sqlite ".backup /data/backup.sqlite"'
docker compose cp php:/data/backup.sqlite ./domain_monitor_backup.sqlite
```

Либо остановить сервис и скопировать volume:

```bash
docker compose stop
docker run --rm -v domain_monitor_data:/data -v "$PWD":/backup alpine \
  tar czf /backup/domain_monitor_data.tar.gz -C /data .
docker compose start
```

Восстановление — распаковать архив обратно в volume при остановленных контейнерах.

---

## Диагностика

```bash
docker compose ps
docker compose logs --tail=200 php
docker compose logs --tail=200 python-api
docker compose logs --tail=200 worker
docker compose logs --tail=200 nginx
```

Проверка БД:

```bash
docker compose exec php php -r '
$pdo = new PDO("sqlite:/data/domain_monitor.sqlite");
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type=\"table\" ORDER BY name") as $r) {
    echo $r[0], PHP_EOL;
}'
```

Частые проблемы:

- **`python-api` unhealthy** — проверьте `INTERNAL_API_TOKEN` и логи; API ждёт применения миграций до 180 секунд.
- **`worker` unhealthy** — heartbeat пишется раз в цикл; подождите `start_period` или проверьте логи.
- **Порт занят** — измените `APP_PORT` в `.env` и выполните `docker compose up -d`.
- **Домен не проверяется** — убедитесь, что его TLD включён в админке и у TLD задан RDAP URL или WHOIS-сервер.
- **`No entries found` для .ru** — это корректный ответ WHOIS, домен свободен.

---

## Структура проекта

```
domain-monitor/
├── app/                      # PHP-приложение
│   ├── bin/                  # migrate.php, check.php
│   ├── public/               # docroot, assets
│   ├── src/                  # Controllers, Services (в т.ч. ShortDomainService), Support
│   └── views/                # шаблоны (в т.ч. pages/available.php)
├── database/migrations/      # 001_init, 002_seed, 003_short_scans_and_feeds, 004_performance_tuning
├── docker/
│   ├── nginx/                # Dockerfile + default.conf
│   ├── php/                  # Dockerfile, php.ini, php-fpm, entrypoint
│   └── python/               # Dockerfile
├── python/app/
│   ├── api.py                # FastAPI
│   ├── worker.py             # фоновый обработчик (2 параллельных цикла)
│   ├── checker.py            # RDAP/WHOIS/DNS-оркестрация
│   ├── rdap.py               # RDAP-клиент с per-host rate limiter
│   ├── feeds.py              # автоматические ленты истекающих доменов
│   ├── short_scan.py         # перебор 3–5 символьных доменов + RDAP-верификация
│   ├── storage.py            # сохранение и история
│   └── discovery/            # адаптеры источников
├── docker-compose.yml
├── .env.example
└── README.md
```

---

## Лицензия

Проект предоставляется для самостоятельного использования. Внешние источники (RDAP-реестры, WHOIS-серверы, Tranco, Majestic) имеют собственные условия использования и rate limits.
