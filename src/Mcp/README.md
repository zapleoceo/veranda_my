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

### Which order route

| User wants | Route |
|---|---|
| A new personal order | `order_pickup_create`, then `order_pickup_status` |
| Add dishes to an open check | `order_guest_open_checks` (or `order_open_checks` for a named table), then `order_staff_append` |
| A new table order for a named guest, asked explicitly | `order_staff_create` (manager operation, never a fallback) |

- `order_guest_open_checks` is read-only. It asks Poster for one guest (`type=clients`) at one venue: the token owner's linked card by default, or an explicit `client_id` (counts against the guest lookup limit). Append only on `match=one`; `none`, `several` and `unconfirmed` mean one question to the user and no write.
- Pickup and staff receipts use separate keys: the same `request_id` does not block a duplicate across routes. After an uncertain write check the status of that route only.


- order_open_checks now returns spot_id, table_id, transaction_id, client_id and guest_name (null if unknown).
- order_guest_lookup returns only a small set of guest IDs and names; refine ambiguous queries and never guess a guest. A staff-level request limit applies across tokens.
- order_staff_create creates a dine-in incoming order for an explicitly selected existing guest.
- order_staff_append adds items to the exact currently open check and expected guest; a check without a linked guest cannot be appended. The existing note is preserved. It does not change the guest, close, pay, or debit a deposit.
- Both require the existing neworder right and the token's write grant, rechecked immediately before writing. Menu cost is bounded before any mutation. A durable user-scoped receipt is claimed before the external call, with a distinct staff request key. Only an explicitly recorded not_sent result can be retried with the same ID. A different payload with the same ID is rejected.
- order_staff_status is read-only. accepted means the incoming order exists but a matching POS check is not proven yet. For create, verified refers to the guest and matching table/check, not the individual products. For append, verified includes the available product quantities. check_required means the outcome cannot be fully verified; never issue a fresh request ID to retry. Modifiers are sent through the existing OrdersService, but the basic transaction-product response is insufficient to verify their exact add-on configuration.
- No guest contacts, balances, payment instruments, or unrelated records are returned. A real order requires explicit user instruction, including target, contents and cost; use mocks for tests.

## Поставки и кассовые смены

Эти инструменты используют действующее право `payday` и работают с токеном только для чтения.
Существующие `payday_supplies` и `payday_cash_shifts` возвращают списки. С `shift_id` второй
возвращает список операций одной смены.

- `payday_supply(supply_id)` возвращает заголовок и позиции накладной, `payday_supply_items(supply_id)`
  возвращает позиции. Поля `amount_minor` и `amount_excl_vat_minor` второго инструмента идут в
  минимальных денежных единицах из ответа Poster. Суммы накладной с неподтверждённым масштабом,
  комментарии, скидки и платежи не выводятся. ID фасовки не означает число упаковок.
- `payday_supply_catalog(kind, search?, after_id?, limit?)` читает один из четырёх справочников.
  `kind`: `suppliers`, `ingredients`, `storages` или `packs`. Страница до 200 записей, курсор
  `next_after_id`. Базовая единица фасовки может иметь пустое имя и неопределённое количество.
  Контакты поставщика и адреса склада в ответ не входят.
- `payday_storage(storage_id)` возвращает ID и название действующего склада из того же справочника.
  Пустому ответу Poster и удалённому складу соответствует `storage: null`.
- `payday_ingredient(ingredient_id)` возвращает ID, название и единицу ингредиента из того же справочника.
  Пустому ответу Poster, скрытому и удалённому ингредиенту соответствует `ingredient: null`.
- `payday_pack(pack_id)` возвращает ID, название, единицу, количество и тип фасовки из того же справочника.
  Пустому ответу Poster и удалённой фасовке соответствует `pack: null`.
- `payday_cash_shift(cash_shift_id)` читает одну смену. `payday_cash_shift_transaction(cash_shift_transaction_id)`
  читает одну операцию. Поля смены с документированными минимальными единицами приведены к VND.
  Масштаб суммы одиночной операции не подтверждён, поэтому её `amount_vnd` остаётся `null`.

## Способы оплаты Payday

`payday_payment_methods(date_from?, date_to?)` показывает `payment_method_id` и `title` для
способов оплаты из видимых закрытых чеков Payday. Период до 31 дня, нужны право `payday` и
обычный токен чтения. Поддерживаются карточные и пользовательские способы той же группы,
которую использует синхронизация Payday.

`payday_payment_method(payment_method_id, date_from?, date_to?)` читает один способ в том же
периоде. Для ID вне доступных чеков возвращается `method: null` без запроса к Poster.

## Сотрудники Poster для Payday

`payday_employees()` возвращает `user_id` и `name` сотрудников из Poster — тот же справочник,
что страница Payday берёт для выпадающих списков. Нужны право `payday` и обычный токен чтения.
Логины, телефоны, роли и ставки не выводятся.

## Финансовые транзакции Payday

`payday_finance_transactions(date_from?, date_to?, after_id?, limit?)` даёт страницу
операций в порядке ID. `payday_finance_transaction(transaction_id, date_from?, date_to?)`
ищет точный ID за тот же период. Период до 31 дня, страница до 200 строк.
Для следующей страницы передайте `next_after_id` с прежними датами.

Оба инструмента доступны с правом `payday` и токеном только для чтения.
Запрашиваются только счета и типы операций существующей страницы Payday,
с проверкой счёта и периода каждой строки. Удалённые операции исключаются.
Итог при недоступном или
неподтверждённом ответе любого счёта возвращается как ошибка. Сумма `amount_vnd`
использует пересчёт Payday. Ответ содержит дату, ID операции и категории, тип
и признак расхода Vietnam Company. Комментарии, балансы и ID сотрудников в ответ не входят.

## Запара

`zapara_day(date)` и `zapara_range(date_from?, date_to?)` требуют право `zapara`, как страница `/zapara`,
и отдают только агрегаты по часам с 9 до 23 (время Вьетнама). `zapara_day` считает закрытые чеки и блюда
(бар и кухня по названию цеха). `zapara_range` считает чеки по дням недели в любом статусе, как график
страницы, и берёт период не длиннее 31 дня.
Оба инструмента отдают либо полный итог, либо ошибку: общий срок 40 секунд, не больше 500 страниц чеков,
неожиданный ответ Poster или повтор курсора прерывают чтение. Страница `/zapara` читает по-прежнему.

## Чеки Бани

`banya_checks(date_from?, date_to?)` — право `banya`, период до 31 дня. Те же чеки, что складываются
в `banya_month_report` и `banya_day_report`: ID и номер чека, время закрытия, ID заведения и стола,
название стола, официант, `sum_minor` и `hookah_sum_minor`. `closed_at` равен `null`, если Poster не
сообщил время закрытия. Клиент, телефон, комментарий, оплата и
состав чека не выводятся. Если полный список получить не успели, возвращается ошибка, а не часть.

## Меню для администратора

`menu_admin_items(search?, status?, page?)` — список и поиск действующих позиций из базы сайта, по 50 на
странице: ID в Poster, название, цена в донгах, цех и категория Poster, ID категории сайта, статус
публикации и переводы `ru`/`en`/`vn`/`ko` (название и описание). `status`: `all`, `published`,
`unpublished`. Себестоимость не выводится. Только чтение: публиковать и править через MCP нельзя.

`menu_admin_product(product_id)` возвращает ID и название блюда или товара, ID категории и цеха.
`menu_admin_workshops(workshop_id?)` возвращает ID и названия действующих цехов.
Если указан ID, запрашивается один цех.
`menu_admin_categories(category_id?)` возвращает ID и названия видимых категорий товаров.
Если указан ID, запрашивается одна категория.
`menu_admin_ingredient_categories()` возвращает список ID и названий категорий ингредиентов
из `menu.getCategoriesIngredients` для выбора корректного ID, без поля 1C.
`menu_admin_ingredient_category(category_id)` возвращает ID и название одной категории ингредиентов.
Запрашивает только эту категорию по ID, без списка и идентификатора 1С.
`menu_admin_prepacks(product_id?)` возвращает ID и названия полуфабрикатов из
активных строк меню. Тип подтверждается данными последней синхронизации, а ID
и название сверяются с ответом Poster. Если указан ID, запрашивается одна запись.

Для инструментов раздела достаточно токена только для чтения с правом `admin`,
как для раздела `/admin/menu`. Ответы содержат поля каталога, перечисленные выше.

## Как добавить инструмент

1. Класс раздела в `Tools/` (наследник `AbstractToolset`): имя, описание, право, аргументы, обработчик.
   Обработчик вызывает готовый сервис раздела; логику страниц сюда не копируем.
2. Новый класс — в список `ToolRegistry` в `src/Bootstrap/container.php`.
3. Право и имя — в `tests/Unit/Mcp/ToolCatalogTest.php`.

Суммы отдаём в целых донгах, за исключением явно названных полей `*_minor`. Для новых инструментов с записью обязательны `readOnly: false`, запись в журнал
до обращения к Poster и защита от повторного запроса.

## Таблицы

`mcp_tokens`, `mcp_calls`, `mcp_write_grants`, `mcp_order_requests`, `mcp_order_reservations`, `mcp_guest_lookup_windows`, `mcp_oauth_codes` — создаются сами (`Repositories/Schema.php`).

Тесты: `tests/Unit/Mcp`, а на настоящей MariaDB — `tests/Integration/Mcp` (отдельная проверка в `ci.yml`).
