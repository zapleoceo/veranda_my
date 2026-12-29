## GitHub → server: автодеплой

Репозиторий: `git@github.com:zapleoceo/veranda_my.git`

На черновике PR CI проверяет синтаксис изменённых PHP, JS и shell-файлов
и согласованность Composer при изменении его файлов. Каждый push в готовый PR
запускает полный набор PHP, JS, shell и MariaDB. Повторить его на том же коммите:
`gh run rerun <номер прогона>`. Если PR был готовым раньше и имеет только короткий
прогон, закройте и откройте его заново.

Решение владельца от 29.12.2026: PR сливается по своему зелёному полному прогону
(merge-коммитом, не squash), обновлять его под новый `main` не нужно. Выпуск из `main`
проверяет этот прогон на head слитого PR. Дерево после слияния не сверяется.
Нет прогона: выпуск останавливается до передачи файлов. Действующий набор JS
проверяет модули и DOM через Node. Отдельного запуска Chromium в этом workflow нет.

**Возврат.** Если выкладка упала на передаче файлов, Composer, проверке PHP или HTTP smoke,
тот же прогон выкладывает последнюю версию, чья выкладка прошла целиком, и проверяет её.
Прогон остаётся красным, в его сводке указаны версия на проде и команда
`git revert -m 1 <SHA>` для отмены слияния через PR. Базу данных выкладка не меняет.
Шаги выкладки лежат в `.github/actions/release`.

**Выкладка не началась.** Если до передачи файлов нет связи с сервером, отменять слияние
не нужно: на сайте прежняя версия. Задание выполняет шаг `Правка ни при чём: …`, по нему
автовыпуск повторяет выкладку каждые 15 минут, а через 2 часа возвращает карточку с причиной.

Для восстановления вручную запустите `Deploy to veranda.my` на ветке `main`.
Этот запуск выполняет полный CI на выбранном SHA, включая MariaDB, перед выкладкой.
Если нужно вернуть прежний код, сначала проведите revert через PR. В обоих режимах
после синхронизации остаются серверные Composer и PHP-проверки и HTTP smoke.

### 1) Что хранится в Git, а что нет

- `.env` и любые `.env.*` не коммитятся.
- Логи (`*.log`) не коммитятся.

Файлы исключений: [.gitignore](file:///d:/Projects/Veranda%20site%202/.gitignore)

### 2) Подготовка SSH-ключа для деплоя (GitHub Actions → сервер)

На своём компьютере сгенерируйте отдельный ключ для GitHub Actions:

```bash
ssh-keygen -t ed25519 -C "github-actions-veranda-deploy" -f ~/.ssh/veranda_github_actions -N ""
```

Добавьте **публичный** ключ на сервер в `~/.ssh/authorized_keys` пользователя, который владеет веб-директориями (обычно `veranda_my_usr`):

```bash
mkdir -p ~/.ssh
chmod 700 ~/.ssh
cat ~/.ssh/veranda_github_actions.pub >> ~/.ssh/authorized_keys
chmod 600 ~/.ssh/authorized_keys
```

### 3) GitHub Secrets (Settings → Secrets and variables → Actions)

Нужные секреты для workflow:

- `SSH_HOST`: IP/домен сервера (например `<SERVER_IP>` или `veranda.my`)
- `SSH_PORT`: `22`
- `SSH_USER`: `veranda_my_usr`
- `DEPLOY_PATH`: `/var/www/veranda_my_usr/data/www/veranda.my`
- `SSH_PRIVATE_KEY`: содержимое приватного ключа `~/.ssh/veranda_github_actions` (целиком, включая строки BEGIN/END)

### 4) Workflow

Workflow деплоя находится тут: [.github/workflows/deploy.yml](file:///d:/Projects/Veranda%20site%202/.github/workflows/deploy.yml)

Триггер: push в ветку `main`.

### 5) Проверка

- Любой push в `main` запускает Action “Deploy to veranda.my”.
- После деплоя workflow выполняет `php -l` на ключевых файлах на сервере.

### 6) Cron / sync на сервере

Все cron-задания выполняются под `/opt/php82/bin/php` пользователем `veranda_my_usr`.
Источник истины — [`cron/crontab.txt`](cron/crontab.txt). Установлен через
`crontab cron/crontab.txt` (резервная копия предыдущей версии хранится в
`~/crontab.bak.YYYYMMDD_HHMMSS`):

```cron
# Kitchen sync — KitchenSyncService->run() (Poster → kitchen_stats), каждые 5 минут
*/5 * * * * /opt/php82/bin/php /var/www/veranda_my_usr/data/www/veranda.my/cron/kitchen_sync.php >> /var/www/veranda_my_usr/data/www/veranda.my/cron.log 2>&1

# Telegram alerts + reservation reminders (обе службы в одном entry-point), каждую минуту
*/1 * * * * /opt/php82/bin/php /var/www/veranda_my_usr/data/www/veranda.my/cron/telegram_alerts.php >> /var/www/veranda_my_usr/data/www/veranda.my/telegram.log 2>&1

# Menu sync — `cron/menu_sync.php` (легаси-логика relocated; ещё не переписана в Slim-style, но файл живёт рядом с другими cron entries). Раз в час.
0 * * * * /opt/php82/bin/php /var/www/veranda_my_usr/data/www/veranda.my/scripts/menu/cron.php >> /var/www/veranda_my_usr/data/www/veranda.my/menu_sync.log 2>&1

# Daily summary — legacy `daily_summary.php` (TODO: переписать в `cron/daily_summary.php`), 03:00
0 3 * * * /opt/php82/bin/php /var/www/veranda_my_usr/data/www/veranda.my/daily_summary.php >> /var/www/veranda_my_usr/data/www/veranda.my/daily_summary.log 2>&1

# Daily booking reminder, 03:00
0 3 * * * /opt/php82/bin/php /var/www/veranda_my_usr/data/www/veranda.my/scripts/reservations/daily_booking_reminder.php >> /var/www/veranda_my_usr/data/www/veranda.my/reservations_daily_reminder.log 2>&1
```

**Важно — почему PHP 8.2, а не 7.4:**

- Кодовая база использует `str_starts_with()`, `readonly`, named args, match — это PHP 8.0+.
- Старый crontab под `/opt/php74/bin/php` падал каждую минуту с `Call to undefined function str_starts_with()` / `veranda_base_url()` и т.п.
- `/opt/php82/bin/php` — единственный путь, согласованный с deploy workflow ([.github/workflows/deploy.yml](.github/workflows/deploy.yml)).

**Установить/обновить crontab вручную (если деплой не покрывает):**

```bash
# на сервере, под veranda_my_usr
crontab -l > ~/crontab.bak.$(date +%Y%m%d_%H%M%S)
# отредактируйте через `crontab -e` или подставьте файл:
crontab /path/to/new_crontab.txt
crontab -l   # проверка
```

**Куда смотреть, если что-то сломалось:**

| Файл | Что внутри |
|------|------------|
| `cron.log` | вывод `cron/kitchen_sync.php` |
| `telegram.log` | вывод `cron/telegram_alerts.php` (alerts + reminders) |
| `menu_sync.log` | вывод `cron/menu_sync.php` (через шим `scripts/menu/cron.php`) |
| `daily_summary.log` | вывод `daily_summary.php` |
| `reservations_daily_reminder.log` | вывод legacy `scripts/reservations/daily_booking_reminder.php` |
| `/var/www/veranda_my_usr/data/logs/veranda.my-frontend.error.log` | nginx + php-fpm ошибки web-запросов |

### 6a) Ежедневный снимок «Итоговый баланс» (payday3)

- Скрипт: [`cron/payday3_daily_shot.php`](cron/payday3_daily_shot.php). Берёт последний снимок из `payday3/balance_shots/` и шлёт его в группу из настроек (`daily`), подпись — «Итоговый баланс».
- Расписание: **каждый час**, строка `0 * * * *` в [`cron/crontab.txt`](cron/crontab.txt). Скрипт сам отправляет только в **08:00 по Asia/Ho_Chi_Minh** и не чаще раза в день (маркер `payday3/balance_shots/.daily_YYYYmmdd`). Поэтому расписание не зависит от летнего времени сервера.
- `CRON_TZ` не использовать: на сервере он не действует. Часовой пояс задан в коде.
- **При выкатке:** на сервере должна стоять ровно эта строка для скрипта, а не старое `0 3 * * *` (то есть 03:00 Kyiv). Летом 03:00 Kyiv — это 07:00 ICT, и отправки не будет вовсе.
- Архив `payday3/balance_shots/` исключён из обоих rsync (`--exclude`), поэтому `--delete` его не трогает.

### 6b) Mini App для гостей `/order` (Telegram)

Что это: меню, оформление доставки и самовывоза, оплата VietQR с автосверкой, статус блюд с кухни, история и профиль гостя. Код — `src/Delivery/`, фронтенд — `order/assets/`, проект — `docs/superpowers/specs/2026-11-29-tma/DESIGN.md`.

Включение (один раз, всё в руках владельца):
1. `.env` на сервере:
   - `TELEGRAM_BOT_TOKEN` — уже есть (бот `@VerandamyBot`, им подписывается initData).
   - Счёт для QR задаётся **в админке: Управление → «Оплата QR» (`/admin/payments`)**: банк, номер счёта, имя владельца; хранится в `system_meta` (`pay_qr_*`), действует и для `/order`, и для `/onlineorder`. Сейчас это виртуальный счёт BIDV `96247VQ9UU` (BOKAREV STANISLAV), который видит SePay. Пока в админке ничего не сохранено, берутся старые ключи `.env` `VIETQR_BANK_BIN` / `VIETQR_ACCOUNT_NO` / `VIETQR_ACCOUNT_NAME`.
   - `SEPAY_API_TOKEN` — уже есть; cron по нему подтягивает переводы, пока заказы ждут оплату.
   - необязательно: `TMA_PICKUP`, `TMA_CASH` (по умолчанию `false`: только предоплата по QR), `TMA_NEW_CLIENT_GROUP_ID` (группа Poster для новых гостей, по умолчанию 1 «Анонимы»), `TMA_DEFAULT_PREP_MIN` (15), `TMA_INITDATA_MAX_AGE` (86400).
   - Минимальный заказ, зона и тариф доставки — общие с `/onlineorder` (`ONLINEORDER_MIN_ORDER_VND`, `ONLINEORDER_MAX_RADIUS_KM`, `ONLINEORDER_DELIVERY_*`). Уведомления персоналу (вкл/выкл, группа и тема) — в админке «Онлайн-заказы» (`/admin/payments`), по умолчанию выключены.
   - **Только предоплата:** QR-заказ сначала живёт только у нас (`tma_orders.state = awaiting`); в Poster он уходит с отметкой «предоплачен» лишь после того, как SePay увидит перевод `VR<номер>` на нужную сумму. Неоплаченный за 30 мин — `expired` (поздний перевод всё равно его отправит). Гость может нажать «Я оплатил — проверить».
2. Cron: строка `* * * * * … cron/tma_orders.php` из [`cron/crontab.txt`](cron/crontab.txt). Без активных заказов скрипт ничего не делает.
3. Кнопка в боте: @BotFather → `/mybots` → @VerandamyBot → Bot Settings → Menu Button → URL `https://veranda.my/order/` (со слэшем: без него Apache отвечает 301 на http), текст «Заказать». Кнопка «Заказать доставку или самовывоз» в ответе на `/start` уже ведёт туда.
4. Проверка: открыть бота с телефона → «Заказать»; в обычном браузере `/order` показывает экран «Откройте в Telegram» — так и должно быть.
   Клиенты: Telegram на Android/iOS и Telegram Web (web.telegram.org/k) — рабочие маршруты. Telegram Desktop на Linux (7.4.x) открывает Mini App только при установленном WebKitGTK (6.0/4.1/4.0) — это зависимость клиента, не сайта; для проверки с Linux используйте Telegram Web.

Таблицы `tma_links` и `tma_orders` создаются сами при первом запросе. Персональных данных гостей в них нет: имя, телефон, адреса и история — только в Poster.

### 7) WhatsApp listener (pm2 + systemd)

`wa_listener/` — Node.js-сервис, который держит WhatsApp Web-сессию через
Baileys и выставляет локальный HTTP-эндпойнт `127.0.0.1:3210` для PHP-сайта.
Используется через `wa_bridge_send($phone, $text)` (см. [tr3/api_context.php](tr3/api_context.php)).

**Управляется через pm2** (2 процесса: `veranda-wa-listener` + `veranda-wa-watchdog`),
а pm2-демон поднимается при загрузке систему systemd-юнитом:

| Источник истины | Путь на сервере |
|------------------|-----------------|
| [`cron/pm2-veranda_my_usr.service`](cron/pm2-veranda_my_usr.service) | `/etc/systemd/system/pm2-veranda_my_usr.service` |

Юнит `Type=oneshot, RemainAfterExit=yes` — `ExecStart=pm2 resurrect` отрабатывает
один раз и оставляет pm2-демон висеть в cgroup. `enabled` — запускается при boot.

**Healthcheck:**

```bash
ssh veranda_my_usr@<SERVER_IP> "curl -sS http://127.0.0.1:3210/healthz"
# {"ok":true,"connected":true,"version":"1.0.0"}
ssh veranda_my_usr@<SERVER_IP> "pm2 list"
```

**Перезапустить вручную:**

```bash
ssh veranda_my_usr@<SERVER_IP> "pm2 restart all"
# или полный цикл через systemd (требует root):
sudo systemctl restart pm2-veranda_my_usr
```

**Логи** pm2 пишет в `~/.pm2/logs/veranda-wa-listener-{out,error}.log` и
`~/.pm2/logs/veranda-wa-watchdog-{out,error}.log`.

**Первоначальная установка systemd-юнита** (одноразово, требует root):

```bash
# 1) Скопировать юнит на сервер
scp cron/pm2-veranda_my_usr.service root@<SERVER_IP>:/etc/systemd/system/

# 2) Включить и запустить
sudo systemctl daemon-reload
sudo systemctl enable --now pm2-veranda_my_usr
```

После любых изменений в pm2 (новые процессы, изменение порядка) — сохранить
дамп: `ssh veranda_my_usr@... pm2 save`. Иначе при ребуте они не восстановятся.

### 8) FastPanel bad_bots.conf — не блокировать webhooks с пустым User-Agent

FastPanel из коробки кладёт в `/etc/nginx/fastpanel2-includes/bad_bots.conf`
правило, которое режет с HTTP 444 любой запрос с **пустым** User-Agent (`^$`):

```nginx
if ($http_user_agent ~* (^$|MegaIndex.ru|DotBot|MauiBot|...)) {
    return 444;
}
```

Это блокирует **все легитимные webhooks** — Telegram, Stripe, GitHub, Slack
и т.д. UA не шлют. Симптом: Telegram `getWebhookInfo` показывает
`last_error_message: "Wrong response from the webhook: 520 <none>"`, а в
`veranda.my-frontend.access.log` POST'ы от Telegram (IP `91.108.x.x`)
закрываются нулевым байтом и статусом 444.

**Фикс (одноразово, требует root):**

```bash
sudo cp /etc/nginx/fastpanel2-includes/bad_bots.conf{,.bak.$(date +%F)}
sudo sed -i 's|(\^\$|(|' /etc/nginx/fastpanel2-includes/bad_bots.conf
sudo nginx -t && sudo systemctl reload nginx
```

Результат — регулярка остаётся с реальными botnet-краулерами
(MegaIndex/DotBot/MJ12Bot/...), но пустой UA больше не считается ботом.
Эталон правильного файла — [`cron/nginx-bad_bots.conf`](cron/nginx-bad_bots.conf).

После любого обновления FastPanel этот файл может быть переписан — проверять
после апдейтов панели.
