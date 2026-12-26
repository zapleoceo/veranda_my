# MCP Веранды

Доступ к разделам сайта из Claude: `https://veranda.my/mcp` (Streamable HTTP, без состояния).

- **Кто входит.** Действующий сотрудник из `/admin/access`. Личный токен создаётся на `/admin/mcp`
  или выдаётся через OAuth (Claude в браузере и на телефоне). В базе лежит только SHA-256 токена.
- **Что видит.** Инструменты по его правам. Токен и права читаются одним запросом к базе на каждое
  обращение, считает их `UserPermissionsService::effective()`, как на сайте: снятое право, отключение сотрудника и отзыв токена действуют сразу. Новые инструменты
  клиент покажет после переподключения.
- **Чей токен.** Токен и код входа привязаны к `users.id`: удалённому и заново добавленному сотруднику старый
  токен не подойдёт.
- **Кто подключается.** Claude (`claude.ai`, `claude.com`) и программы на том же компьютере. Список —
  `Services/RedirectUris.php`. Регистрация программы ничего не пишет в базу (`Services/ClientId.php`).
- **Журнал.** Каждый вызов — строка в `mcp_calls`: сотрудник, токен, инструмент, аргументы (вместо свободного текста — его длина), итог.
  Хранится 180 дней. Если записать не вышло, данные не отдаются.
- **Чего не отдаём.** Контакты гостей и имена за пределами нового инструмента заказа, комментарии к броням, текст банковских переводов от гостей, удалённые брони, скрытые письма и платежи,
  ставки сотрудников, почту блогеров. Открывать ли их, решает владелец.
- **Первый инструмент записи — личный самовывоз.** `order_pickup_create` вызывает существующий
  OrderPlacementService, а не собственную реализацию Poster. Требуется право neworder, активный
  токен с явно включенным режимом записи в /admin/mcp (старые токены остаются только для чтения), числовой Telegram ID сотрудника (настроен администратором в «Доступ») и уже привязанная
  через Mini App личная карта гостя. Нельзя передать чужой Telegram ID, телефон или ID карты.
  Перед вызовом нужен однозначный заказ пользователя; аргументы включают ключ request_id,
  верхнюю границу стоимости и выбранный способ оплаты cash/wallet. Повтор ключа не создаёт
  новый заказ. Номер резерва сохраняется до обращения к Poster; при потере ответа order_pickup_status
  проверяет тот же номер и точную метку Poster без записи. Если итог неизвестен, не выдавайте новый ключ.
  Статус placed означает создание заказа, не готовность и не оплату.
  Запись в журнал до изменения обязательна.

## Залы и столы для брони

`reservation_halls(spot_id)` и `reservation_tables(spot_id, hall_id)` — только чтение. Как на
странице бронирований, требуются `reservations` и дополнительно `vposter_button` либо `admin`
(администратору `reservations` выдаётся действующим правилом сайта). Оба инструмента доступны
с токеном только для чтения. Для этих двух инструментов **обязательно** задайте положительный
`POSTER_SPOT_ID` в конфигурации (см. `.env.example`). Разрешён ровно этот ID; при
отсутствующей, некорректной настройке или другом ID чтения не будет. В отличие от старой
страницы бронирований (`ReservationsController`), которая по умолчанию использует spot 1,
MCP не подставляет заведение автоматически. Зал проверяется по данным Poster этого
заведения перед получением его столов. Удалённые и чужие строки не возвращаются.

Пустой список Poster или список только из идентифицируемых удалённых/чужих записей
может дать пустой результат. Неподдерживаемый ответ или непустой список без единой
идентифицируемой записи — ошибка, а не подтверждение пустого зала. Максимум 100 строк
залового списка, 200 строк списка столов и 200 строк сохранённых настроек одного зала;
подписи — до 80 символов корректного UTF-8. Превышение любого лимита возвращает ошибку
без частичного результата, чтобы не принять неполный список за полный.

Инструменты вызывают только GET `spots.getSpotTablesHalls` и `spots.getTableHallTables` и
читают сохранённые настройки столов scoped SELECT по заведению и залу. Нет записи в кэш,
синхронизации или создания настроек, изменения броней, заказов или платёжных данных. Обычный
журнал вызовов MCP остаётся обязательным. Столы возвращаются в том же безопасном наборе полей,
что список для выбора стола: ID Poster, подписи/номер и сохранённый флаг `bookable`
(`null` — настройки нет). Имён гостей, контактов, комментариев и данных о чеках нет.
`bookable` — настройка стола, а не подтверждение свободного времени.

## Staff neworder

- order_open_checks now returns spot_id, table_id, transaction_id, client_id and guest_name (null if unknown).
- order_guest_lookup returns only a small set of guest IDs and names; refine ambiguous queries and never guess a guest. A staff-level request limit applies across tokens.
- order_staff_create creates a dine-in incoming order for an explicitly selected existing guest.
- order_staff_append adds items to the exact currently open check and expected guest; zero is valid only for explicitly unbound checks. The existing note is preserved. It does not change the guest, close, pay, or debit a deposit.
- Both require the existing neworder right and the token's write grant, rechecked immediately before writing. Menu cost is bounded before any mutation. A durable user-scoped receipt is claimed before the external call, with a distinct staff request key. Only an explicitly recorded not_sent result can be retried with the same ID. A different payload with the same ID is rejected.
- order_staff_status is read-only. accepted means the incoming order exists but a matching POS check is not proven yet. For create, verified refers to the guest and matching table/check, not the individual products. For append, verified includes the available product quantities. check_required means the outcome cannot be fully verified; never issue a fresh request ID to retry. Modifiers are sent through the existing OrdersService, but the basic transaction-product response is insufficient to verify their exact add-on configuration.
- No guest contacts, balances, payment instruments, or unrelated records are returned. A real order requires explicit user instruction, including target, contents and cost; use mocks for tests.

## Как добавить инструмент

1. Класс раздела в `Tools/` (наследник `AbstractToolset`): имя, описание, право, аргументы, обработчик.
   Обработчик вызывает готовый сервис раздела; логику страниц сюда не копируем.
2. Новый класс — в список `ToolRegistry` в `src/Bootstrap/container.php`.
3. Право и имя — в `tests/Unit/Mcp/ToolCatalogTest.php`.

Суммы отдаём в целых донгах. Для новых инструментов с записью обязательны `readOnly: false`, запись в журнал
до обращения к Poster и защита от повторного запроса.

## Таблицы

`mcp_tokens`, `mcp_calls`, `mcp_write_grants`, `mcp_order_requests`, `mcp_order_reservations`, `mcp_guest_lookup_windows`, `mcp_oauth_codes` — создаются сами (`Repositories/Schema.php`).

Тесты: `tests/Unit/Mcp`, а на настоящей MariaDB — `tests/Integration/Mcp` (отдельная проверка в `ci.yml`).
