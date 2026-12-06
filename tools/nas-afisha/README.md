# Подготовка фильмов Veranda

Работает отдельно от сайта и Telegram-бота: раз в минуту читает опубликованный русский календарь (наследует сохранение и откат в AfishaStore). Задержка до минуты после появления правки **на сайте**. Предварительно опубликованная следующая неделя учитывается, когда сайт переключается на неё в понедельник ICT. Недатированные, старые и нераспознанные записи не порождают догадки.

**Без параметров это только чтение.** Python 3.9+ с системной базой часовых поясов; сторонних Python-пакетов нет. Для подтверждения русской аудиодорожки нужен ffprobe; для создания тестового видеоролика — ffmpeg. Без доступного ffprobe или метки ru/rus файл не помечается готовым. 
- `python3 afisha.py` — сводка реальной недели, без NAS и записи.
- `python3 -m unittest -v` из этой директории — временная тестовая папка и имитатор Download Station. Проверяет, в частности, один разреженный файл 1,3 ГБ, ручной файл и повторный запуск.
- `python3 afisha.py --apply --config /закрытый/путь/config.json` — рабочий режим, только при явных флагах в закрытом конфиге. Не запускайте cron очистки автоматически после установки.

## Подключение на NAS (или с надёжным прямым путём к томам NAS)

1. Приложение требует штатную HTTPS-сессию Download Station, приватный рабочий каталог, подлинное расположение томов и разрешённый каталог релизов. Используйте уже согласованную учётную запись с минимальными правами, не администратора. Папка для живых файлов **только** Downloads/Afisha; библиотека только для чтения. Укажите корни реальной видеотеки, иначе дубликаты нельзя исключить. Исполнитель и Download Station должны иметь доступ к одной и той же выделенной папке (POSIX или подтверждённые DSM ACL). Файловая система должна поддерживать nofollow, flock и SQLite.
2. Вне веб-корня и репозитория создайте private state dir и настоящий конфиг (права 0700 / 0600). Возьмите структуру из config.example.json. Передавайте AFISHA_DS_PASSWORD через защищённое окружение задачи; не через командную строку, журнал, Git или чат. URL DSM должен иметь проверяемый сертификат; приложение не отключает проверку TLS и не следует редиректам. Не открывайте порты в интернет для этой задачи. Локальный хост NAS может быть за NAT.
3. Закрытый, контролируемый оператором каталог — JSON-массив записей вида `{"title":"Название","year":2025,"approved":true,"rights_ref":"идентификатор разрешённого источника","audio":["ru"],"bytes":1500000000,"sha256":"<64 hex>","url":"https://approved.example/film.mkv"}`. Только прямые стабильные HTTPS-файлы MP4/MKV у перечисленных поставщиков, без query, авторизационных токенов, редиректов или подписок. Нужны проверенные право использования для этой площадки и метаданные. Нет подтверждения либо совпали два варианта — не скачивать. Текущее ограничение: приложение сверяет точные название+год; другие написания не угадывает. Источники не берутся из свободного текста Telegram.
4. После проверки адреса DSM, credential, доступа к томам и поставщика протестируйте контролируемый разрешённый пример отдельно, затем включите enable_downloads; после приёмки отдельно enable_cleanup. Для рабочего режима DSM Task Scheduler запускает приведённую команду раз в минуту (или эквивалентный штатный scheduler). UTC сервера допустим, расчёты используют Asia/Ho_Chi_Minh. В 22:00–23:59 воскресенья удаляются **только** записи данной недели. При полном пропуске окна старые файлы сохраняются до ручной проверки. Не удаляет произвольные старые задачи и не обходит права.
5. Потерянный ответ create: worker ищет единственную соответствующую задачу строго по URL, API-имени владельца и уникальной папке; не создаёт второй экземпляр. Неоднозначные результаты или неожиданные файлы сохраняются. При неожиданных ответах — сопоставить ledger с Download Station вручную, ничего не сбрасывать. Целостность медиа при удалении проверяется по SHA-256 и размеру. Не помещайте ручные файлы в принадлежащие worker каталоги. При удалении API возвращает результат для каждого ID; force_complete выключен. Не включает настройки NAS и не меняет права автоматически.

Официальные методы Synology: [Download Station Web API, pp. 21–26](https://global.download.synology.com/download/Document/Software/DeveloperGuide/Package/DownloadStation/All/enu/Synology_Download_Station_Web_API.pdf). На реальном NAS требуется проверить доступную версию Task через SYNO.API.Info, destination и точный возврат поля username.

### Optional reviewed torrent resolver (default off)

This is an adapter for a specific approved publisher/distributor contract, **not** a generic tracker search, mirror, or RuTracker API. There are no credentials, bundled releases, external recommendations or default endpoints. When a new showing matches a local, rights-cleared release by exact title and year, the worker fetches that release's preconfigured opaque HTTPS lookup URL; no film titles, personal data, search terms or credentials are sent. Agents can discover the actual download dynamically, but first-time titles missing a reviewed catalog entry are skipped, not guessed.

Set `enable_reviewed_torrents` explicitly to true only after reviewing the specific distribution rights (including redistribution by BitTorrent), single-file public swarm, filename, size, Russian track and hashes with the distributor. Example **schema**, not a live record:

```json
{"title":"Example","year":2026,"approved":true,"rights_ref":"publisher grant for this exact release","bytes":1500000000,"audio":["ru"],"sha256":"<64 lowercase hex of final file>","torrent":{"single_file_public_reviewed":true,"btih":"<40 lowercase hex of raw v1 info dictionary>","filename":"Example.mkv","lookup_url":"https://distributor.example/releases/123"}}
```

A configured HTTPS hostname (under `allowed_hosts`) must return exactly one JSON key: `{"magnet":"magnet:?xt=urn:btih:<40hex>"}` or `{"torrent_url":"https://distributor.example/release.torrent"}`. In the latter case the small no-redirect metainfo is read and checked for v1 single-file public format, safe name, correct size, consistent piece data and pinned hash. Only a canonical trackerless magnet is handed to DSM: embedded trackers, web seeds, credentials, alternative URIs and redirects are not passed through. This requires public peers via DHT; no claim of compatibility with private trackers. Invalid/ambiguous results, missing rights, private swarms and unknown existing BT tasks fail closed. The implementation relies on an exact magnet URI and destination in DSM's task detail; some versions may not expose these. Such tasks stay unverified. Do not weaken ownership checks or enable cleanup to fix them. Either actual share path `Download/Afisha` or `Downloads/Afisha` must match the local mount exactly. Manual files and unrelated station tasks remain off limits.

### Optional automatic search (default off)

An existing Download Station worker can now search an explicitly configured distributor JSON catalog for an upcoming, public screening that is not in the local approved list. The worker sends only normalized `title`, `year`, and `language=ru` as form fields over HTTPS and never follows redirects. Use an operator-controlled or authorized distributor endpoint; enabling the setting does not install a catalog or connect to any tracker. A minimal config is:

```json
"catalog_search": {
  "enabled": false,
  "search_url": "https://catalog.example/search",
  "allowed_hosts": ["catalog.example"]
}
```

Enable only with `enable_reviewed_torrents` and an authorized live search endpoint. Leave the local approved catalog as an empty JSON array if it has no entries. The endpoint must return a JSON object with a `releases` array (at most 20). Every release uses the approved torrent record schema above, plus `"russian_dub":true`, `"embedded_ads":false`, and numeric `"resolution":1080`. It remains subject to exact title/year, allowed download hosts, 1.3–4 GB, known Russian audio, rights, file hash, and torrent validation. It chooses the highest declared resolution and skips ties rather than picking blindly. The distributor must verify the advertised dub and lack of embedded ads. A local approved entry is authoritative and is never replaced by a remote result. An empty list, malformed result or unavailable catalog does not start a download. A recorded job prevents repeated search and enqueueing for the same screening as long as it remains registered. Existing one-minute scheduler instructions still apply; no cleanup or notification switch is enabled by this option.

### Optional Telegram download status (default off)

Set `telegram_reporting.enabled` only for the intended forum group and topic,
using the exact integer `chat_id` and `topic_id`, plus an explicit
`public_source_hosts` list. The existing scoped sender must have permission to
post and edit its own messages in that topic. Inject `AFISHA_TELEGRAM_BOT_TOKEN`
from the deployment's existing secret store at runtime; do not put IDs/tokens
in a committed config or change any existing broadcast route. Transport is
the official Telegram Bot API. No attempt to infer a group or topic is made.

For each locally approved release, set `telegram_public_source` to a reviewed,
anonymous HTTPS **source page** without credentials, tokens or fragments.
URLs are queryless except for exactly
`https://rutracker.org/forum/viewtopic.php?t=<positive decimal topic ID>`
when `rutracker.org` is explicitly allowed; that exception applies only to
display links, not to searches, requests, trackers or download URLs.
The agent never shares magnets, torrent files or the distributor lookup URL.
With reporting enabled, new jobs without an approved public source are skipped
with `telegram-missing-public-source`; other releases are unaffected.

One new message per active calendar week, when the first newly enqueued job
is actually visible in Download Station. It shows the film name as a link,
expected size and current status. Further titles and status changes edit the
same message; “Готов к просмотру” follows actual file and audio validation.
No old-week replay, historical backfill, cleanup announcement or heartbeat.
If Telegram's initial acknowledgement is missing, the worker preserves the
attempt and does not resend. Inspect the configured topic and reconcile
the known message ID with its ledger before resuming; guessing an ID or
resetting the ledger can create duplicates. A changed topic/chat/sender will
not repost within the same week.
