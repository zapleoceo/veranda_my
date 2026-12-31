<?php

declare(strict_types=1);

use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Infrastructure\Logger;
use App\Infrastructure\TelegramBotClient;
use App\Services\KitchenOnlineService;
use App\Services\UserPermissionsService;
use App\Services\MenuPublicService;
use App\Services\PosterReservationsService;
use App\Services\RawdataService;
use App\Services\ReservationMessagingService;
use App\Services\ReservationsService;
use App\Payday3\Contracts\LinkRepositoryInterface;
use App\Payday3\Contracts\PosterRepositoryInterface;
use App\Payday3\Contracts\SepayRepositoryInterface;
use App\Payday3\Repositories\LinkRepository;
use App\Payday3\Repositories\PosterRepository;
use App\Payday3\Repositories\SepayRepository;
use App\Payday3\Http\PageDataAssembler;
use App\Payday3\Http\Payday3Controller;
use App\Payday3\Http\Actions\LinksAction;
use App\Payday3\Http\Actions\AutoLinkAction;
use App\Payday3\Http\Actions\ManualLinkAction;
use App\Payday3\Http\Actions\UnlinkAction;
use App\Payday3\Http\Actions\ClearLinksAction;
use App\Payday3\Http\Actions\ClearDayAction;
use App\Payday3\Http\Actions\SepaySyncAction;
use App\Payday3\Http\Actions\PosterSyncAction;
use App\Payday3\Contracts\ReconciliationServiceInterface;
use App\Payday3\Contracts\DayResetServiceInterface;
use App\Payday3\Contracts\PosterSyncServiceInterface;
use App\Payday3\Contracts\SepaySyncServiceInterface;
use App\Payday3\Contracts\MailServiceInterface;
use App\Payday3\Contracts\FinanceServiceInterface;
use App\Payday3\Contracts\OutLinkRepositoryInterface;
use App\Payday3\Contracts\OutReconciliationServiceInterface;
use App\Payday3\Services\ReconciliationService;
use App\Payday3\Services\DayResetService;
use App\Payday3\Services\PosterSyncService;
use App\Payday3\Services\SepaySyncService;
use App\Payday3\Services\MailImapService;
use App\Payday3\Services\FinancePosterService;
use App\Payday3\Services\OutReconciliationService;
use App\Payday3\Repositories\OutLinkRepository;
use App\Payday3\Http\Actions\OutAutoLinkAction;
use App\Payday3\Http\Actions\OutManualLinkAction;
use App\Payday3\Http\Actions\OutUnlinkAction;
use App\Payday3\Http\Actions\OutClearLinksAction;
use App\Payday3\Http\Actions\MailHideAction;
use App\Payday3\Http\Actions\ActualBalanceAction;
use App\Payday3\Contracts\ActualBalanceRepositoryInterface;
use App\Payday3\Repositories\ActualBalanceRepository;
use App\Payday3\Contracts\PosterApiProviderInterface;
use App\Payday3\Contracts\TelegramNotifierInterface;
use App\Payday3\Contracts\PosterCashShiftServiceInterface;
use App\Payday3\Contracts\PosterSuppliesServiceInterface;
use App\Payday3\Contracts\PosterCheckServiceInterface;
use App\Payday3\Services\PosterApiProvider;
use App\Payday3\Services\TelegramNotifier;
use App\Payday3\Services\PosterCashShiftService;
use App\Payday3\Services\PosterCashShiftReader;
use App\Payday3\Services\PosterPaymentMethodReader;
use App\Payday3\Services\PosterSupplyCatalog;
use App\Payday3\Services\PosterSupplyReader;
use App\Payday3\Services\PosterSuppliesService;
use App\Payday3\Services\PosterCheckService;
use App\Payday3\Services\PosterLookupService;
use App\Payday3\Services\JsonLocalSettingsRepository;
use App\Payday3\Services\DbLocalSettingsRepository;
use App\Payday3\Contracts\PosterLookupServiceInterface;
use App\Payday3\Contracts\LocalSettingsRepositoryInterface;
use App\Payday3\Http\Actions\PosterCashShiftListAction;
use App\Payday3\Http\Actions\PosterCashShiftDetailAction;
use App\Payday3\Http\Actions\PosterSuppliesListAction;
use App\Payday3\Http\Actions\PosterSupplyChangeAccountAction;
use App\Payday3\Http\Actions\PosterCheckFindAction;
use App\Payday3\Http\Actions\PosterCheckRemoveAction;
use App\Payday3\Http\Actions\PosterEmployeesAction;
use App\Payday3\Http\Actions\PosterFinanceAccountsAction;
use App\Payday3\Http\Actions\PosterFinanceCategoriesAction;
use App\Payday3\Http\Actions\PosterCheckListAction;
use App\Payday3\Http\Actions\PosterBalanceSnapshotAction;
use App\Payday3\Http\Actions\SettingsAction;
use App\Payday3\Http\Actions\InDataAction;
use App\Payday3\Http\Actions\FinanceTransfersAction;
use App\Payday3\Http\Actions\BalanceScreenshotAction;
use App\Payday3\Http\Actions\BalanceShotsAction;
use App\Payday3\Http\Actions\BalanceShotFileAction;
use App\Payday3\Http\Actions\BalanceSyncPlanAction;
use App\Payday3\Http\Actions\BalanceSyncCommitAction;
use App\Payday3\Contracts\BalanceSyncServiceInterface;
use App\Payday3\Services\BalanceSyncService;
use App\Payday3\Http\Actions\PosterTransactionCreateAction;
use App\Payday3\Contracts\PosterTransactionCreateServiceInterface;
use App\Payday3\Services\PosterTransactionCreateService;
use App\Payday3\Contracts\FinanceTransferServiceInterface;
use App\Payday3\Services\FinanceTransferService;
use App\Payday3\Contracts\PosterBalanceServiceInterface;
use App\Payday3\Services\PosterBalanceService;
use App\Schedule\Contracts\EmployeeRateRepositoryInterface;
use App\Schedule\Contracts\EmployeesProviderInterface;
use App\Schedule\Contracts\HallsProviderInterface;
use App\Schedule\Contracts\SnapshotRepositoryInterface;
use App\Schedule\Contracts\StaffTagRepositoryInterface;
use App\Schedule\Contracts\ZoneRepositoryInterface;
use App\Schedule\Http\Actions\AddZoneAction;
use App\Schedule\Http\Actions\DebugPosterAction;
use App\Schedule\Http\Actions\DeleteSnapshotAction;
use App\Schedule\Http\Actions\DeleteZoneAction;
use App\Schedule\Http\Actions\ListSnapshotsAction;
use App\Schedule\Http\Actions\LoadAction;
use App\Schedule\Http\Actions\LoadSnapshotAction;
use App\Schedule\Http\Actions\ReloadPosterAction;
use App\Schedule\Http\Actions\RenameSnapshotAction;
use App\Schedule\Http\Actions\SaveAction;
use App\Schedule\Http\Actions\SaveStaffTagsAction;
use App\Schedule\Http\Actions\SaveVersionAction;
use App\Schedule\Http\JsonResponder;
use App\Schedule\Http\ScheduleController;
use App\Schedule\Infrastructure\SchemaManager;
use App\Schedule\Services\HeatmapBuilder;
use App\Schedule\Services\PeriodBuilder;
use App\Schedule\Repositories\EmployeeRateRepository;
use App\Schedule\Repositories\MetaCache;
use App\Schedule\Repositories\SnapshotRepository;
use App\Schedule\Repositories\StaffTagRepository;
use App\Schedule\Repositories\ZoneRepository;
use App\Schedule\Services\PosterEmployeesProvider;
use App\Schedule\Services\PosterHallsProvider;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;

return [
    ResponseFactoryInterface::class => fn() => new ResponseFactory(),

    Database::class => fn() => Database::getInstance(),

    UserPermissionsService::class        => fn($c) => new UserPermissionsService(fn() => $c->get(Database::class)),
    KitchenOnlineService::class         => fn($c) => new KitchenOnlineService($c->get(Database::class)),
    RawdataService::class               => fn($c) => new RawdataService($c->get(Database::class)),
    MenuPublicService::class            => fn($c) => new MenuPublicService(
        $c->get(Database::class),
        new \App\Delivery\Services\DishStopService(
            $c->get(Database::class), businessLunch: Config::bool('BUSINESS_LUNCH_SCHEDULE'),
        ),
    ),
    ReservationsService::class          => fn($c) => new ReservationsService($c->get(Database::class)),
    PosterReservationsService::class    => fn() => new PosterReservationsService(),
    ReservationMessagingService::class  => fn() => new ReservationMessagingService(),

    HttpClient::class => fn() => new HttpClient(timeoutSeconds: 10),

    TelegramBotClient::class => fn() => new TelegramBotClient(
        token: Config::require('TELEGRAM_BOT_TOKEN'),
        http: new HttpClient(timeoutSeconds: 15)
    ),

    LoggerInterface::class => fn() => Logger::get(),

    // ─── @Veranda_aibot (finance drafts) ─────────────────────
    'aibot.webhook_secret' => fn($c) => new \App\Middleware\WebhookSecretMiddleware(
        $c->get(ResponseFactoryInterface::class), 'AIBOT_WEBHOOK_SECRET', false
    ),
    \App\AiBot\FinanceDraftService::class => fn($c) => new \App\AiBot\FinanceDraftService(
        new \App\AiBot\MysqlFinanceDraftRepository($c->get(Database::class)),
        $c->get(\App\Payday3\Contracts\PosterTransactionCreateServiceInterface::class),
        $c->get(\App\Payday3\Contracts\PosterApiProviderInterface::class),
        $c->get(\App\Payday3\Contracts\LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\PosterLookupServiceInterface::class),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
        null,
        $c->get(\App\AiBot\FinanceAuthorizerInterface::class),
    ),
    \App\Infrastructure\TelegramUserDirectory::class => fn($c) => new \App\Infrastructure\TelegramUserDirectory($c->get(Database::class)),
    \App\AiBot\FinanceAuthorizerInterface::class => fn($c) => new \App\AiBot\UserFinanceAuthorizer($c->get(\App\Infrastructure\TelegramUserDirectory::class)),
    'aibot.telegram' => fn() => new TelegramBotClient(token: Config::require('ai_tg_bot'), http: new HttpClient(timeoutSeconds: 15)),
    \App\AiBot\AiBotWebhookController::class => fn($c) => new \App\AiBot\AiBotWebhookController(
        \App\AiBot\AiBotConfig::fromConfig($c->get(\App\AiBot\FinanceAuthorizerInterface::class)),
        $c->get(\App\AiBot\FinanceDraftService::class),
        // Отдельный бот: токен ai_tg_bot, не основной @VerandamyBot.
        $c->get('aibot.telegram'),
        new \App\AiBot\PayoutParser(),
        new \App\AiBot\LlmPayoutExtractor(\App\Infrastructure\AiBrokerClient::fromConfig()),
        $c->get(LoggerInterface::class),
        null,
        null,
        $c->get(\App\AiBot\OfficeTaskService::class),
    ),
    // Приём задач в офис: право aibot_office (отдельное от aibot_finance). Отправителя в офис пока нет.
    \App\AiBot\OfficeTaskService::class => fn($c) => new \App\AiBot\OfficeTaskService(
        \App\AiBot\AiBotConfig::fromConfig($c->get(\App\AiBot\FinanceAuthorizerInterface::class)),
        $c->get(\App\AiBot\OfficeTaskRepositoryInterface::class),
        $c->get('aibot.telegram'),
        new \App\AiBot\TelegramPermissionAuthorizer($c->get(\App\Infrastructure\TelegramUserDirectory::class), 'aibot_office'),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
        $c->get(LoggerInterface::class),
    ),
    \App\AiBot\OfficeTaskRepositoryInterface::class => fn($c) => new \App\AiBot\MysqlOfficeTaskRepository($c->get(Database::class)),
    // Отправка в офис: реальная только при непустых OFFICE_API_URL и OFFICE_SERVICE_TOKEN, иначе заглушки (БД/сеть не трогаются).
    \App\AiBot\OfficeApiClient::class => fn() => \App\AiBot\OfficeWiring::client(\App\AiBot\OfficeWiring::config()),
    \App\AiBot\OfficeOutboxSenderInterface::class => fn($c) => $c->get(\App\AiBot\OfficeApiClient::class) === null
        ? new \App\AiBot\NullOfficeOutboxSender() // не настроено: ни БД, ни токен Telegram не нужны
        : \App\AiBot\OfficeWiring::sender(
        $c->get(\App\AiBot\OfficeApiClient::class),
        $c->get(\App\AiBot\OfficeTaskRepositoryInterface::class),
        $c->get(LoggerInterface::class),
        $c->get('aibot.telegram'),
    ),
    \App\AiBot\OfficePollerInterface::class => fn($c) => $c->get(\App\AiBot\OfficeApiClient::class) === null
        ? new \App\AiBot\NullOfficePoller()
        : \App\AiBot\OfficeWiring::poller(
        $c->get(\App\AiBot\OfficeApiClient::class),
        $c->get(\App\AiBot\OfficeTaskRepositoryInterface::class),
        $c->get(\App\AiBot\OfficeOutboxSenderInterface::class),
        $c->get(\App\AiBot\OfficeTaskService::class),
        $c->get('aibot.telegram'),
        $c->get(LoggerInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
    ),

    // ─── Payday3 ──────────────────────────────────────────────
    SepayRepositoryInterface::class  => fn($c) => new SepayRepository($c->get(Database::class)),
    PosterRepositoryInterface::class => fn($c) => new PosterRepository($c->get(Database::class)),
    LinkRepositoryInterface::class   => fn($c) => new LinkRepository($c->get(Database::class)),
    PageDataAssembler::class => fn($c) => new PageDataAssembler(
        $c->get(SepayRepositoryInterface::class),
        $c->get(PosterRepositoryInterface::class),
        $c->get(LinkRepositoryInterface::class),
    ),
    Payday3Controller::class => fn($c) => new Payday3Controller($c->get(PageDataAssembler::class)),
    ReconciliationServiceInterface::class => fn($c) => new ReconciliationService(
        $c->get(SepayRepositoryInterface::class),
        $c->get(PosterRepositoryInterface::class),
        $c->get(LinkRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface::class),
    ),
    // Incoming bank row ↔ Poster finance income (money without a check).
    \App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface::class =>
        fn($c) => new \App\Payday3\Repositories\IncomeFinanceLinkRepository($c->get(Database::class)),
    \App\Payday3\Contracts\IncomeFinanceReconciliationServiceInterface::class =>
        fn($c) => new \App\Payday3\Services\IncomeFinanceReconciliationService(
            $c->get(SepayRepositoryInterface::class),
            $c->get(FinanceServiceInterface::class),
            $c->get(\App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface::class),
            $c->get(LinkRepositoryInterface::class),
            $c->get(OutLinkRepositoryInterface::class),
        ),
    \App\Payday3\Http\Actions\IncomeLinksController::class =>
        fn($c) => new \App\Payday3\Http\Actions\IncomeLinksController(
            $c->get(\App\Payday3\Contracts\IncomeFinanceReconciliationServiceInterface::class),
            $c->get(\App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface::class),
            $c->get(\App\Payday3\Services\ManualLinker::class),
        ),
    // Shared infrastructure for the payday3 money/destructive operations.
    \App\Payday3\Services\ManualLinker::class =>
        fn($c) => new \App\Payday3\Services\ManualLinker($c->get(Database::class)),
    \App\Payday3\Contracts\AuditLogInterface::class =>
        fn($c) => new \App\Payday3\Repositories\AuditLogRepository($c->get(Database::class)),
    \App\Payday3\Contracts\NamedLockInterface::class =>
        fn($c) => new \App\Payday3\Repositories\MysqlNamedLock($c->get(Database::class)),
    \App\Payday3\Contracts\SessionStoreInterface::class =>
        fn() => new \App\Payday3\Http\PhpSessionStore(),
    LinksAction::class      => fn($c) => new LinksAction($c->get(LinkRepositoryInterface::class)),
    AutoLinkAction::class   => fn($c) => new AutoLinkAction(
        $c->get(ReconciliationServiceInterface::class),
        $c->get(LinkRepositoryInterface::class),
    ),
    ManualLinkAction::class => fn($c) => new ManualLinkAction(
        $c->get(ReconciliationServiceInterface::class),
        $c->get(LinkRepositoryInterface::class),
        $c->get(\App\Payday3\Services\ManualLinker::class),
    ),
    UnlinkAction::class     => fn($c) => new UnlinkAction(
        $c->get(ReconciliationServiceInterface::class),
        $c->get(LinkRepositoryInterface::class),
    ),
    ClearLinksAction::class => fn($c) => new ClearLinksAction(
        $c->get(ReconciliationServiceInterface::class),
    ),
    DayResetServiceInterface::class => fn($c) => new DayResetService($c->get(Database::class)),
    ClearDayAction::class    => fn($c) => new ClearDayAction($c->get(DayResetServiceInterface::class)),
    // Credentials are read here, once — services never touch $_ENV.
    SepaySyncServiceInterface::class  => fn($c) => new SepaySyncService(
        $c->get(Database::class),
        Config::get('SEPAY_API_TOKEN'),
        Config::get('SEPAY_ACCOUNT_NUMBER'),
    ),
    SepaySyncAction::class            => fn($c) => new SepaySyncAction($c->get(SepaySyncServiceInterface::class)),
    PosterSyncServiceInterface::class => fn($c) => new PosterSyncService(
        $c->get(Database::class),
        $c->get(PosterApiProviderInterface::class),
    ),
    PosterSyncAction::class           => fn($c) => new PosterSyncAction($c->get(PosterSyncServiceInterface::class)),

    // ─── Payday3 OUT mode ──────────────────────────────────────
    MailServiceInterface::class       => fn($c) => new MailImapService(
        $c->get(Database::class),
        Config::get('MAIL_USER'),
        Config::get('MAIL_PASS'),
    ),
    FinanceServiceInterface::class    => fn($c) => $c->get(FinancePosterService::class),
    FinancePosterService::class       => fn($c) => new FinancePosterService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
    ),
    OutLinkRepositoryInterface::class => fn($c) => new OutLinkRepository($c->get(Database::class)),
    OutReconciliationServiceInterface::class => fn($c) => new OutReconciliationService(
        $c->get(MailServiceInterface::class),
        $c->get(FinanceServiceInterface::class),
        $c->get(OutLinkRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface::class),
    ),
    // OUT side is three endpoints so the JS can fan out — IMAP
    // ( ~2s ), Poster finance ( ~500ms ) and the DB link query
    // ( ~50ms ) now run concurrently instead of summing.
    \App\Payday3\Http\Actions\OutMailAction::class    => fn($c) => new \App\Payday3\Http\Actions\OutMailAction(
        $c->get(MailServiceInterface::class),
    ),
    \App\Payday3\Http\Actions\OutFinanceAction::class => fn($c) => new \App\Payday3\Http\Actions\OutFinanceAction(
        $c->get(FinanceServiceInterface::class),
    ),
    \App\Payday3\Http\Actions\OutLinksAction::class   => fn($c) => new \App\Payday3\Http\Actions\OutLinksAction(
        $c->get(OutLinkRepositoryInterface::class),
    ),
    OutAutoLinkAction::class   => fn($c) => new OutAutoLinkAction(
        $c->get(OutReconciliationServiceInterface::class),
        $c->get(OutLinkRepositoryInterface::class),
    ),
    OutManualLinkAction::class => fn($c) => new OutManualLinkAction(
        $c->get(OutReconciliationServiceInterface::class),
        $c->get(OutLinkRepositoryInterface::class),
        $c->get(\App\Payday3\Services\ManualLinker::class),
    ),
    OutUnlinkAction::class     => fn($c) => new OutUnlinkAction(
        $c->get(OutReconciliationServiceInterface::class),
        $c->get(OutLinkRepositoryInterface::class),
    ),
    OutClearLinksAction::class => fn($c) => new OutClearLinksAction(
        $c->get(OutReconciliationServiceInterface::class),
    ),
    MailHideAction::class      => fn($c) => new MailHideAction($c->get(MailServiceInterface::class)),
    \App\Payday3\Http\Actions\SepayHideAction::class => fn($c) => new \App\Payday3\Http\Actions\SepayHideAction(
        $c->get(SepayRepositoryInterface::class),
    ),

    // ─── Payday3 balances footer ───────────────────────────────
    ActualBalanceRepositoryInterface::class => fn($c) => new ActualBalanceRepository($c->get(Database::class)),
    ActualBalanceAction::class              => fn($c) => new ActualBalanceAction($c->get(ActualBalanceRepositoryInterface::class)),

    // ─── Payday3 Poster integrations (replaces payday2 fallbacks) ─
    PosterApiProviderInterface::class       => fn()   => new PosterApiProvider(Config::get('POSTER_API_TOKEN')),

    // LocalSettings — DB-backed (payday3_settings.config_json). On the
    // first boot the table is empty so DbLocalSettingsRepository pulls
    // values from the JSON repository (payday3/local_config.json) and
    // writes them in — zero-touch migration for live deployments.
    LocalSettingsRepositoryInterface::class => function ($c) {
        $json = new JsonLocalSettingsRepository(
            primaryPath: dirname(__DIR__, 2) . '/payday3/local_config.json',
        );
        return new DbLocalSettingsRepository($c->get(Database::class), $json);
    },
    TelegramNotifierInterface::class        => fn($c) => new TelegramNotifier(
        $c->get(LocalSettingsRepositoryInterface::class),
        Config::get('TELEGRAM_BOT_TOKEN') !== '' ? Config::get('TELEGRAM_BOT_TOKEN') : Config::get('TG_BOT_TOKEN'),
    ),

    PosterCashShiftServiceInterface::class  => fn($c) => new PosterCashShiftService($c->get(PosterApiProviderInterface::class)),
    PosterSuppliesServiceInterface::class   => fn($c) => new PosterSuppliesService($c->get(PosterApiProviderInterface::class)),
    PosterCashShiftReader::class            => fn($c) => new PosterCashShiftReader($c->get(PosterApiProviderInterface::class)),
    PosterSupplyCatalog::class             => fn($c) => new PosterSupplyCatalog($c->get(PosterApiProviderInterface::class)),
    PosterPaymentMethodReader::class       => fn($c) => new PosterPaymentMethodReader(
        $c->get(PosterApiProviderInterface::class),
        $c->get(PosterRepositoryInterface::class),
    ),
    PosterSupplyReader::class              => fn($c) => new PosterSupplyReader($c->get(PosterApiProviderInterface::class)),
    PosterCheckServiceInterface::class      => fn($c) => new PosterCheckService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(TelegramNotifierInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\SessionStoreInterface::class),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
    ),
    PosterLookupServiceInterface::class     => fn($c) => new PosterLookupService($c->get(PosterApiProviderInterface::class)),

    PosterCashShiftListAction::class        => fn($c) => new PosterCashShiftListAction($c->get(PosterCashShiftServiceInterface::class)),
    PosterCashShiftDetailAction::class      => fn($c) => new PosterCashShiftDetailAction($c->get(PosterCashShiftServiceInterface::class)),
    PosterSuppliesListAction::class         => fn($c) => new PosterSuppliesListAction($c->get(PosterSuppliesServiceInterface::class)),
    PosterSupplyChangeAccountAction::class  => fn($c) => new PosterSupplyChangeAccountAction($c->get(PosterSuppliesServiceInterface::class)),
    PosterCheckFindAction::class            => fn($c) => new PosterCheckFindAction($c->get(PosterCheckServiceInterface::class)),
    PosterCheckRemoveAction::class          => fn($c) => new PosterCheckRemoveAction($c->get(PosterCheckServiceInterface::class)),
    PosterEmployeesAction::class            => fn($c) => new PosterEmployeesAction($c->get(PosterLookupServiceInterface::class)),
    PosterFinanceAccountsAction::class      => fn($c) => new PosterFinanceAccountsAction($c->get(PosterLookupServiceInterface::class)),
    PosterFinanceCategoriesAction::class    => fn($c) => new PosterFinanceCategoriesAction($c->get(PosterLookupServiceInterface::class)),
    PosterCheckListAction::class            => fn($c) => new PosterCheckListAction($c->get(PosterCheckServiceInterface::class)),
    PosterBalanceServiceInterface::class    => fn($c) => new PosterBalanceService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
    ),
    PosterBalanceSnapshotAction::class      => fn($c) => new PosterBalanceSnapshotAction($c->get(PosterBalanceServiceInterface::class)),
    SettingsAction::class                   => fn($c) => new SettingsAction(
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
    ),

    // ─── Payday3 IN AJAX-refresh + Финансовые транзакции ──────
    InDataAction::class => fn($c) => new InDataAction($c->get(PageDataAssembler::class)),
    // Request-scoped memo of Poster reads (shared by vietnam()/tips()
    // and the UPLD duplicate check) — one instance per request.
    \App\Payday3\Services\FinanceTransferFetcher::class => fn($c) => new \App\Payday3\Services\FinanceTransferFetcher(
        $c->get(PosterApiProviderInterface::class),
    ),
    FinanceTransferServiceInterface::class => fn($c) => new FinanceTransferService(
        $c->get(\App\Payday3\Services\FinanceTransferFetcher::class),
        $c->get(LinkRepositoryInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(PosterApiProviderInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
    ),
    \App\Payday3\Contracts\GrabTopUpServiceInterface::class => fn($c) => new \App\Payday3\Services\GrabTopUpService(
        $c->get(FinanceTransferServiceInterface::class),
        $c->get(\App\Payday3\Services\FinanceTransferFetcher::class),
        $c->get(ActualBalanceRepositoryInterface::class),
        $c->get(PosterBalanceServiceInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(PosterApiProviderInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
    ),
    FinanceTransfersAction::class => fn($c) => new FinanceTransfersAction(
        $c->get(FinanceTransferServiceInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\GrabTopUpServiceInterface::class),
    ),
    \App\Payday3\Http\Actions\FinanceTransferCreateAction::class => fn($c) =>
        new \App\Payday3\Http\Actions\FinanceTransferCreateAction(
            $c->get(FinanceTransferServiceInterface::class),
            $c->get(\App\Payday3\Contracts\GrabTopUpServiceInterface::class),
        ),
    \App\Payday3\Repositories\BalanceShotAuthors::class =>
        fn($c) => new \App\Payday3\Repositories\BalanceShotAuthors(fn() => $c->get(Database::class)),
    BalanceScreenshotAction::class => fn($c) => new BalanceScreenshotAction(
        $c->get(TelegramNotifierInterface::class),
        $c->get(LoggerInterface::class),
        new \App\Payday3\Services\BalanceShotStore(\App\Payday3\Services\BalanceShotStore::defaultDir()),
        $c->get(ActualBalanceRepositoryInterface::class),
        $c->get(PosterBalanceServiceInterface::class),
        $c->get(\App\Payday3\Repositories\BalanceShotAuthors::class),
    ),
    BalanceShotsAction::class => fn($c) => new BalanceShotsAction(
        new \App\Payday3\Services\BalanceShotStore(\App\Payday3\Services\BalanceShotStore::defaultDir()),
        $c->get(\App\Payday3\Repositories\BalanceShotAuthors::class), $c->get(LoggerInterface::class),
    ),
    BalanceShotFileAction::class  => fn() => new BalanceShotFileAction(new \App\Payday3\Services\BalanceShotStore(\App\Payday3\Services\BalanceShotStore::defaultDir())),

    // ─── Balance UPLD flow (Факт. − Poster → finance.createTransactions)
    BalanceSyncServiceInterface::class => fn($c) => new BalanceSyncService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\SessionStoreInterface::class),
        $c->get(ActualBalanceRepositoryInterface::class),
        $c->get(PosterBalanceServiceInterface::class),
        $c->get(\App\Payday3\Services\FinanceTransferFetcher::class),
    ),
    BalanceSyncPlanAction::class => fn($c) => new BalanceSyncPlanAction(
        $c->get(BalanceSyncServiceInterface::class),
    ),
    BalanceSyncCommitAction::class => fn($c) => new BalanceSyncCommitAction(
        $c->get(BalanceSyncServiceInterface::class),
    ),

    // ─── "+" create Poster transaction from an OUT-mail row ───
    PosterTransactionCreateServiceInterface::class => fn($c) => new PosterTransactionCreateService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
    ),
    PosterTransactionCreateAction::class => fn($c) => new PosterTransactionCreateAction(
        $c->get(PosterTransactionCreateServiceInterface::class),
    ),

    // ─── /neworder (live Poster menu → create incoming order) ───
    // SOLID separation: one provider per Poster API concern (menu,
    // locations, open checks), one service for writes (orders). All
    // injected via interfaces so future tests can swap fakes in.
    \App\Order\Contracts\PosterMenuProviderInterface::class    => fn($c) =>
        new \App\Order\Services\PosterMenuProvider($c->get(PosterApiProviderInterface::class)),
    \App\Order\Contracts\PosterLocationProviderInterface::class => fn($c) =>
        new \App\Order\Services\PosterLocationProvider($c->get(PosterApiProviderInterface::class)),
    \App\Order\Contracts\OpenChecksProviderInterface::class    => fn($c) =>
        new \App\Order\Services\OpenChecksProvider($c->get(PosterApiProviderInterface::class)),
    \App\Order\Contracts\OrdersServiceInterface::class         => fn($c) =>
        new \App\Order\Services\OrdersService($c->get(PosterApiProviderInterface::class)),

    \App\Order\Http\NewOrderController::class                  => fn()  =>
        new \App\Order\Http\NewOrderController(),
    \App\Order\Http\Actions\MenuAction::class                  => fn($c) =>
        new \App\Order\Http\Actions\MenuAction($c->get(\App\Order\Contracts\PosterMenuProviderInterface::class)),
    \App\Order\Http\Actions\LocationsAction::class             => fn($c) =>
        new \App\Order\Http\Actions\LocationsAction($c->get(\App\Order\Contracts\PosterLocationProviderInterface::class)),
    \App\Order\Http\Actions\OpenChecksAction::class            => fn($c) =>
        new \App\Order\Http\Actions\OpenChecksAction($c->get(\App\Order\Contracts\OpenChecksProviderInterface::class)),
    \App\Order\Http\Actions\OrderCreateAction::class           => fn($c) =>
        new \App\Order\Http\Actions\OrderCreateAction($c->get(\App\Order\Contracts\OrdersServiceInterface::class)),
    \App\Order\Http\Actions\OrderAppendAction::class           => fn($c) =>
        new \App\Order\Http\Actions\OrderAppendAction($c->get(\App\Order\Contracts\OrdersServiceInterface::class)),
    \App\Order\Http\Middleware\CsrfMiddleware::class           => fn()  =>
        new \App\Order\Http\Middleware\CsrfMiddleware(),

    // ─── /onlineorder — public customer delivery checkout ───────
    // Same SOLID layering as /neworder, delivery-specific concerns
    // behind interfaces: geocoding (Google ↔ Nominatim), delivery
    // quoting (Grab live ↔ Maxim ↔ keyless distance tariff ↔ none),
    // courier dispatch, payment QR, Telegram alerts. These closures
    // ARE the provider factories — OnlineOrderConfig decides which
    // implementation backs each interface, swap via .env, zero code.
    \App\OnlineOrder\Contracts\PaymentAccountSourceInterface::class => fn($c) =>
        new \App\OnlineOrder\Infrastructure\SystemMetaPaymentAccountSource(fn() => $c->get(Database::class)),

    \App\OnlineOrder\Infrastructure\OnlineOrderConfig::class => fn($c) =>
        new \App\OnlineOrder\Infrastructure\OnlineOrderConfig(
            $c->get(\App\OnlineOrder\Contracts\PaymentAccountSourceInterface::class)
        ),

    \App\OnlineOrder\Contracts\GeocoderInterface::class => function ($c) {
        $cfg = $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class);
        // Google needs a server-usable key; Nominatim is the keyless
        // fallback that works the day the page ships.
        if ($cfg->geocoderName() === 'google' && $cfg->googleServerKey() !== '') {
            return new \App\OnlineOrder\Services\GoogleGeocoder($c->get(HttpClient::class), $cfg->googleServerKey());
        }
        return new \App\OnlineOrder\Services\NominatimGeocoder($c->get(HttpClient::class));
    },

    // Concrete ride-hailing providers (each implements quote + dispatch).
    \App\OnlineOrder\Services\GrabDeliveryProvider::class => fn($c) =>
        new \App\OnlineOrder\Services\GrabDeliveryProvider(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
            $c->get(HttpClient::class),
        ),
    \App\OnlineOrder\Services\MaximDeliveryProvider::class => fn($c) =>
        new \App\OnlineOrder\Services\MaximDeliveryProvider(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
            $c->get(HttpClient::class),
        ),

    \App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface::class => function ($c) {
        $cfg = $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class);
        return match ($cfg->deliveryMode()) {
            'live'     => $cfg->deliveryProviderName() === 'maxim'
                ? $c->get(\App\OnlineOrder\Services\MaximDeliveryProvider::class)
                : $c->get(\App\OnlineOrder\Services\GrabDeliveryProvider::class),
            'distance' => new \App\OnlineOrder\Services\DistanceTariffProvider($cfg),
            default    => new \App\OnlineOrder\Services\NullDeliveryProvider($cfg->deliveryProviderName()),
        };
    },

    \App\OnlineOrder\Services\DeliveryQuoteService::class => fn($c) =>
        new \App\OnlineOrder\Services\DeliveryQuoteService(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
            $c->get(\App\OnlineOrder\Contracts\GeocoderInterface::class),
            $c->get(\App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface::class),
        ),

    // One Poster writer for every customer checkout (/onlineorder, /order).
    \App\OnlineOrder\Contracts\IncomingOrderWriterInterface::class => fn($c) =>
        new \App\OnlineOrder\Services\PosterIncomingOrderWriter(
            $c->get(PosterApiProviderInterface::class),
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class)->spotId(),
        ),
    \App\OnlineOrder\Contracts\IncomingOrderServiceInterface::class => fn($c) =>
        new \App\OnlineOrder\Services\IncomingOrderService(
            $c->get(\App\OnlineOrder\Contracts\IncomingOrderWriterInterface::class),
        ),
    \App\OnlineOrder\Contracts\PaymentQrProviderInterface::class => fn($c) =>
        new \App\OnlineOrder\Services\VietQrPaymentProvider(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
        ),
    \App\OnlineOrder\Contracts\OrderNotifierInterface::class => fn() =>
        new \App\OnlineOrder\Services\TelegramOrderNotifier(),

    \App\OnlineOrder\Http\OnlineOrderController::class => fn($c) =>
        new \App\OnlineOrder\Http\OnlineOrderController(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
        ),
    \App\OnlineOrder\Http\Actions\QuoteAction::class => fn($c) =>
        new \App\OnlineOrder\Http\Actions\QuoteAction(
            $c->get(\App\OnlineOrder\Services\DeliveryQuoteService::class),
        ),
    'onlineorder.lunch_catalog' => fn($c) => function (array $catalog) use ($c): array {
        try {
            return $c->get(\App\Delivery\Services\GuestMenuService::class)->filterCheckoutLunch($catalog, true);
        } catch (\Throwable) {
            return \App\Delivery\Services\BusinessLunchMenu::filterCheckout(\App\Delivery\Services\BusinessLunchMenu::filterBreakfast($catalog), [], null);
        }
    },
    \App\Order\Http\Actions\MenuAction::PUBLIC_DELIVERY => fn($c) => new \App\Order\Http\Actions\MenuAction(
        $c->get(\App\Order\Contracts\PosterMenuProviderInterface::class),
        $c->get('onlineorder.lunch_catalog'),
    ),
    \App\OnlineOrder\Http\Actions\OrderCreateAction::class => function ($c) {
        $cfg = $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class);
        // Courier auto-dispatch only exists when a real provider is
        // live — the same object that quoted (Grab/Maxim implement
        // both interfaces); null otherwise.
        $dispatch = null;
        if ($cfg->hasTaxiDispatch()) {
            $provider = $c->get(\App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface::class);
            if ($provider instanceof \App\OnlineOrder\Contracts\TaxiDispatchInterface) {
                $dispatch = $provider;
            }
        }
        return new \App\OnlineOrder\Http\Actions\OrderCreateAction(
            $c->get(\App\Order\Contracts\PosterMenuProviderInterface::class),
            $c->get(\App\OnlineOrder\Services\DeliveryQuoteService::class),
            $c->get(\App\OnlineOrder\Contracts\IncomingOrderServiceInterface::class),
            $c->get(\App\OnlineOrder\Contracts\PaymentQrProviderInterface::class),
            $c->get(\App\OnlineOrder\Contracts\OrderNotifierInterface::class),
            new \App\OnlineOrder\Infrastructure\SubmitThrottle(),
            $cfg,
            $dispatch,
            businessLunchCatalog: $c->get('onlineorder.lunch_catalog'),
        );
    },

    // ─── /poster-app — POS iframe widget for PIN-learning + shift tracking ───
    // All Domain/Contracts/Repositories/Services/Actions live under
    // src/PosterApp/ — separate namespace, separate tables, isolated
    // from Order/. Auth between widget and backend is a stateless
    // 12h HMAC token (no cookies — iframe-friendly).
    \App\PosterApp\Infrastructure\Schema::class                       => fn($c) =>
        new \App\PosterApp\Infrastructure\Schema($c->get(Database::class)),
    \App\PosterApp\Infrastructure\PosterAppConfig::class              => fn()   =>
        new \App\PosterApp\Infrastructure\PosterAppConfig(),
    \App\PosterApp\Infrastructure\PosterAppToken::class               => fn($c) =>
        new \App\PosterApp\Infrastructure\PosterAppToken(
            $c->get(\App\PosterApp\Infrastructure\PosterAppConfig::class),
        ),
    \App\PosterApp\Contracts\EmployeePinRepositoryInterface::class    => fn($c) =>
        new \App\PosterApp\Repositories\EmployeePinRepository(
            $c->get(Database::class),
            $c->get(\App\PosterApp\Infrastructure\Schema::class),
        ),
    \App\PosterApp\Contracts\WorkShiftRepositoryInterface::class      => fn($c) =>
        new \App\PosterApp\Repositories\WorkShiftRepository(
            $c->get(Database::class),
            $c->get(\App\PosterApp\Infrastructure\Schema::class),
        ),
    \App\PosterApp\Services\PinAuthService::class                     => fn($c) =>
        new \App\PosterApp\Services\PinAuthService(
            $c->get(\App\PosterApp\Contracts\EmployeePinRepositoryInterface::class),
        ),
    \App\PosterApp\Services\WorkShiftService::class                   => fn($c) =>
        new \App\PosterApp\Services\WorkShiftService(
            $c->get(\App\PosterApp\Contracts\WorkShiftRepositoryInterface::class),
        ),
    \App\PosterApp\Http\PosterAppController::class                    => fn($c) =>
        new \App\PosterApp\Http\PosterAppController(
            $c->get(\App\PosterApp\Infrastructure\PosterAppConfig::class),
        ),
    \App\PosterApp\Http\Actions\WidgetLoginAction::class              => fn($c) =>
        new \App\PosterApp\Http\Actions\WidgetLoginAction(
            $c->get(\App\PosterApp\Services\PinAuthService::class),
            $c->get(\App\PosterApp\Services\WorkShiftService::class),
            $c->get(\App\PosterApp\Infrastructure\PosterAppToken::class),
        ),
    \App\PosterApp\Http\Actions\WidgetShiftStartAction::class         => fn($c) =>
        new \App\PosterApp\Http\Actions\WidgetShiftStartAction(
            $c->get(\App\PosterApp\Services\WorkShiftService::class),
            $c->get(\App\PosterApp\Infrastructure\PosterAppToken::class),
        ),
    \App\PosterApp\Http\Actions\WidgetShiftEndAction::class           => fn($c) =>
        new \App\PosterApp\Http\Actions\WidgetShiftEndAction(
            $c->get(\App\PosterApp\Services\WorkShiftService::class),
            $c->get(\App\PosterApp\Infrastructure\PosterAppToken::class),
        ),
    \App\PosterApp\Http\Middleware\PosterOriginMiddleware::class      => fn()   =>
        new \App\PosterApp\Http\Middleware\PosterOriginMiddleware(),

    // ─── Schedule (shift planner) ─────────────────────────────
    // SchemaManager is a singleton — all schedule repos receive it and
    // call ensure() in their constructor. ensure() is gated by a static
    // flag + version stamp in system_meta, so DDL runs at most once per
    // deploy + once per process.
    SchemaManager::class                     => fn($c) => new SchemaManager($c->get(Database::class)),
    MetaCache::class                         => fn($c) => new MetaCache($c->get(Database::class)),
    SnapshotRepositoryInterface::class       => fn($c) => new SnapshotRepository($c->get(Database::class), $c->get(SchemaManager::class)),
    ZoneRepositoryInterface::class           => fn($c) => new ZoneRepository($c->get(Database::class), $c->get(SchemaManager::class)),
    StaffTagRepositoryInterface::class       => fn($c) => new StaffTagRepository($c->get(Database::class), $c->get(SchemaManager::class)),
    // Hourly-rate store shared with the /employees/ page (employee_rates).
    EmployeeRateRepositoryInterface::class   => fn($c) => new EmployeeRateRepository($c->get(Database::class), $c->get(SchemaManager::class)),
    EmployeesProviderInterface::class        => fn($c) => new PosterEmployeesProvider(
        $c->get(StaffTagRepositoryInterface::class),
        $c->get(EmployeeRateRepositoryInterface::class),
        $c->get(MetaCache::class),
        Config::get('POSTER_API_TOKEN', ''),
    ),
    HallsProviderInterface::class            => fn($c) => new PosterHallsProvider(
        $c->get(MetaCache::class),
        Config::get('POSTER_API_TOKEN', ''),
    ),
    // ScheduleController is auto-wired by PHP-DI: each constructor arg
    // (services + 12 action instances) gets resolved by type-hint.
    // No explicit factory — keeps DI graph simple and avoids the
    // ContainerInterface-injection issue that broke prod earlier.

    // ─── Bloggers (referral system) ───────────────────────────
    // Poster I/O + local cashback store behind interfaces so BloggerService
    // stays pure domain logic (unit-tested with fakes). BloggersController
    // auto-wires from BloggerService.
    \App\Bloggers\Contracts\PosterClientsGatewayInterface::class => fn($c) =>
        new \App\Bloggers\Services\PosterClientsGateway($c->get(PosterApiProviderInterface::class)),
    \App\Bloggers\Contracts\BloggerRepositoryInterface::class => fn($c) =>
        new \App\Bloggers\Repositories\BloggerRepository($c->get(Database::class)),
    \App\Bloggers\Services\BloggerService::class => fn($c) =>
        new \App\Bloggers\Services\BloggerService(
            $c->get(\App\Bloggers\Contracts\PosterClientsGatewayInterface::class),
            $c->get(\App\Bloggers\Contracts\BloggerRepositoryInterface::class),
        ),

    // ─── /order — guest Telegram Mini App ──────────────────────
    // Guest data lives in Poster; we keep only tg→client links and the
    // Mini App side of an order (tma_links, tma_orders).
    \App\Delivery\Infrastructure\OrderAppConfig::class => fn($c) =>
        new \App\Delivery\Infrastructure\OrderAppConfig(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
            $c->get(\App\Delivery\Infrastructure\DeliveryRules::class),
        ),
    \App\Delivery\Infrastructure\InitDataValidator::class => function ($c) {
        $cfg = $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class);
        return new \App\Delivery\Infrastructure\InitDataValidator($cfg->botToken(), $cfg->initDataMaxAge());
    },
    \App\Delivery\Http\TelegramAuthMiddleware::class => fn($c) =>
        new \App\Delivery\Http\TelegramAuthMiddleware(
            $c->get(\App\Delivery\Infrastructure\InitDataValidator::class),
            $c->get(ResponseFactoryInterface::class),
        ),
    \App\Delivery\Contracts\GuestDirectoryInterface::class => fn($c) =>
        new \App\Delivery\Services\PosterGuestDirectory(
            $c->get(PosterApiProviderInterface::class),
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->newClientGroupId(),
        ),
    \App\Delivery\Contracts\GuestLinkRepositoryInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlGuestLinkRepository($c->get(Database::class)),
    \App\Delivery\Contracts\GuestOrderRepositoryInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlGuestOrderRepository($c->get(Database::class)),
    \App\Delivery\Contracts\KitchenStatsInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlKitchenStats($c->get(Database::class)),
    \App\Delivery\Contracts\IncomingPaymentsInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlIncomingPayments($c->get(Database::class)),
    \App\Delivery\Contracts\PosterOrderFeedInterface::class => fn($c) =>
        new \App\Delivery\Services\PosterOrderFeed($c->get(PosterApiProviderInterface::class)),
    \App\Delivery\Contracts\GuestNotifierInterface::class => function ($c) {
        $cfg = $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class);
        return new \App\Delivery\Services\TelegramGuestNotifier($cfg->botToken(), $c->get(\App\Delivery\Infrastructure\StaffNotifySettings::class));
    },
    \App\Delivery\Infrastructure\StaffNotifySettings::class => fn($c) =>
        new \App\Delivery\Infrastructure\StaffNotifySettings(fn() => $c->get(Database::class)),
    // Where the bot's reports go (/admin/telegram → «Куда что отправлять»).
    \App\Infrastructure\TelegramRoutes::class => fn($c) =>
        new \App\Infrastructure\TelegramRoutes(fn() => $c->get(Database::class)),
    // Whether the Mini App takes orders (open cash shift, from 10:00, staff pause) + the group status message.
    \App\Delivery\Services\OrderIntake::class => fn($c) =>
        new \App\Delivery\Services\OrderIntake(
            fn() => $c->get(Database::class),
            new \App\Delivery\Services\PosterCashShift($c->get(PosterApiProviderInterface::class)),
            $c->get(\App\Delivery\Infrastructure\StaffNotifySettings::class),
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->botToken(),
        ),
    \App\Delivery\Services\DishStopService::class => fn($c) => new \App\Delivery\Services\DishStopService(
        $c->get(Database::class),
        // «Не готовим» hides the dish on the register (menu.updateDish visible[spot]).
        new \App\Delivery\Services\PosterDishVisibility(
            $c->get(PosterApiProviderInterface::class),
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class)->spotId(),
        ),
        // Stop changes update the browsing menu and the kitchen board.
        static function () use ($c): void {
            $c->get(\App\Order\Services\CachingMenuProvider::class)->invalidateProducts();
            $token = $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->botToken();
            $chat  = trim((string) Config::get('TELEGRAM_CHAT_ID', ''));
            if ($token === '' || $chat === '') return;
            (new \App\Services\KitchenBoardStops(
                $c->get(Database::class),
                new \App\Repositories\MetaRepository($c->get(Database::class)),
                new \App\Infrastructure\TelegramBotClient($token, new \App\Infrastructure\HttpClient(timeoutSeconds: 6), $chat),
                \App\Services\TelegramAlertService::stoplistKeyboard($c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->botUsername()),
            ))->refresh();
        },
        businessLunch: Config::bool('BUSINESS_LUNCH_SCHEDULE'),
    ),
    \App\Delivery\Http\DishStopController::class => fn($c) => new \App\Delivery\Http\DishStopController(
        $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)),
    \App\Delivery\Http\StopListController::class => fn($c) => new \App\Delivery\Http\StopListController(
        $c->get(\App\Delivery\Services\DishStopService::class), $c->get(\App\Delivery\Services\GuestMenuService::class)),
    \App\Order\Services\CachingMenuProvider::class => fn($c) =>
        new \App\Order\Services\CachingMenuProvider(
            $c->get(\App\Order\Contracts\PosterMenuProviderInterface::class),
            Config::privateDir('cache'),
        ),
    \App\Delivery\Services\GuestMenuService::class => fn($c) =>
        new \App\Delivery\Services\GuestMenuService(
            $c->get(\App\Order\Services\CachingMenuProvider::class),
            $c->get(\App\Delivery\Contracts\KitchenStatsInterface::class),
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->defaultPrepMin(),
            // Checkout prices against the live menu, never the cache.
            $c->get(\App\Order\Contracts\PosterMenuProviderInterface::class),
            // Sections, categories and dishes as the site menu (/links/menu) shows them.
            $c->get(\App\Delivery\Contracts\SiteMenuLayoutInterface::class),
            $c->get(\App\Delivery\Services\DishStopService::class),
        ),
    \App\Delivery\Contracts\SiteMenuLayoutInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlSiteMenuLayout(fn() => $c->get(Database::class)),
    \App\Delivery\Services\GuestAccountService::class => fn($c) =>
        new \App\Delivery\Services\GuestAccountService(
            $c->get(\App\Delivery\Contracts\GuestDirectoryInterface::class),
            $c->get(\App\Delivery\Contracts\GuestLinkRepositoryInterface::class),
            $c->get(\App\Delivery\Infrastructure\InitDataValidator::class),
            $c->get(\App\Delivery\Contracts\HiddenAddressRepositoryInterface::class),
            $c->get(\App\Delivery\Contracts\AddressLabelRepositoryInterface::class),
        ),
    \App\Delivery\Contracts\AddressLabelRepositoryInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlAddressLabelRepository($c->get(Database::class)),
    \App\Delivery\Contracts\HiddenAddressRepositoryInterface::class => fn($c) =>
        new \App\Delivery\Repositories\MysqlHiddenAddressRepository($c->get(Database::class)),
    \App\Delivery\Services\LocationService::class => fn($c) =>
        new \App\Delivery\Services\LocationService(
            $c->get(\App\OnlineOrder\Contracts\GeocoderInterface::class),
            new \App\Delivery\Infrastructure\GoogleLinkExpander(),
        ),
    \App\Delivery\Services\StageNotifier::class => fn($c) =>
        new \App\Delivery\Services\StageNotifier(
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Contracts\GuestNotifierInterface::class),
            // The guest gets the QR right in the bot chat.
            // Our own PNG (Telegram fetches it; img.vietqr.io now serves SVG).
            static fn(\App\Delivery\Domain\GuestOrder $o): ?string =>
                $c->get(\App\Delivery\Services\GuestPaymentService::class)->view($o) === null ? null
                    : preg_replace('#^http://#', 'https://', rtrim(Config::baseUrl(), '/'))
                        . $c->get(\App\Delivery\Services\GuestPaymentService::class)->qrPath($o->payableVnd(), $o->reference(), true),
            preg_replace('#^http://#', 'https://', rtrim(Config::baseUrl(), '/')) . '/order/',
            // «🔔 Новый заказ» → the chat/topic of route new_order on /admin/telegram.
            static function (string $html) use ($c): void {
                $to = $c->get(\App\Infrastructure\TelegramRoutes::class)->target('new_order');
                $token = $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->botToken();
                if ($to === null || $token === '') return;
                $ok = (new \App\Infrastructure\TelegramBotClient($token, new \App\Infrastructure\HttpClient(timeoutSeconds: 8), $to['chat']))
                    ->sendMessage($html, $to['thread']);
                if (!$ok) error_log('[tma/new_order] notice not delivered to ' . $to['chat']);
            },
        ),
    \App\Delivery\Services\GuestPaymentService::class => fn($c) =>
        new \App\Delivery\Services\GuestPaymentService(
            $c->get(\App\OnlineOrder\Contracts\PaymentQrProviderInterface::class),
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Contracts\IncomingPaymentsInterface::class),
            // QR image URLs are signed with a key derived from the bot token.
            ($t = $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class)->botToken()) !== '' ? hash('sha256', 'tma-qr|' . $t) : '',
        ),
    \App\Delivery\Services\OrderTrackingService::class => fn($c) =>
        new \App\Delivery\Services\OrderTrackingService(
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Contracts\PosterOrderFeedInterface::class),
            $c->get(\App\Delivery\Contracts\KitchenStatsInterface::class),
            $c->get(\App\Delivery\Services\GuestPaymentService::class),
            $c->get(\App\Delivery\Services\StageNotifier::class),
            $c->get(\App\Delivery\Infrastructure\DeliveryRules::class),
        ),
    // Mini App delivery: the owner's zone, flat fee and cash limit (/admin/payments).
    \App\Delivery\Infrastructure\DeliveryRules::class => fn($c) =>
        new \App\Delivery\Infrastructure\DeliveryRules(fn() => $c->get(Database::class)),
    'tma.quotes' => fn($c) =>
        new \App\OnlineOrder\Services\DeliveryQuoteService(
            $c->get(\App\OnlineOrder\Infrastructure\OnlineOrderConfig::class),
            $c->get(\App\OnlineOrder\Contracts\GeocoderInterface::class),
            $c->get(\App\OnlineOrder\Contracts\DeliveryQuoteProviderInterface::class),
            $c->get(\App\Delivery\Infrastructure\DeliveryRules::class),
        ),
    \App\Delivery\Services\OrderPlacementService::class => fn($c) =>
        new \App\Delivery\Services\OrderPlacementService(
            $c->get(\App\Delivery\Services\GuestAccountService::class),
            $c->get(\App\Delivery\Services\GuestMenuService::class),
            new \App\Order\Services\CartPricer(),
            $c->get('tma.quotes'),
            $c->get(\App\OnlineOrder\Contracts\IncomingOrderWriterInterface::class),
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Services\StageNotifier::class),
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class),
            $c->get(\App\Delivery\Contracts\PosterOrderFeedInterface::class),
            $c->get(\App\Delivery\Services\LocationService::class),
            $c->get(\App\Delivery\Infrastructure\DeliveryRules::class),
            $c->get(\App\Delivery\Services\OrderIntake::class),
        ),
    \App\Delivery\Services\OrderHistoryService::class => fn($c) =>
        new \App\Delivery\Services\OrderHistoryService(
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Contracts\GuestDirectoryInterface::class),
            $c->get(\App\Delivery\Services\OrderTrackingService::class),
            $c->get(\App\Delivery\Services\GuestMenuService::class),
        ),
    \App\Delivery\Http\OrderApiController::class => fn($c) =>
        new \App\Delivery\Http\OrderApiController(
            $c->get(\App\Delivery\Services\GuestAccountService::class),
            $c->get(\App\Delivery\Services\GuestMenuService::class),
            $c->get('tma.quotes'),
            $c->get(\App\Delivery\Services\OrderPlacementService::class),
            $c->get(\App\Delivery\Services\OrderTrackingService::class),
            $c->get(\App\Delivery\Services\OrderHistoryService::class),
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class),
            new \App\Delivery\Infrastructure\FileRateLimiter(Config::privateDir('cache')),
            $c->get(\App\Delivery\Services\LocationService::class),
            $c->get(\App\Delivery\Services\PaymentConfirmationService::class),
            $c->get(\App\Delivery\Services\OrderIntake::class),
            $c->get(\App\Delivery\Services\DishStopService::class),
        ),
    \App\Delivery\Services\PaymentConfirmationService::class => fn($c) =>
        new \App\Delivery\Services\PaymentConfirmationService(
            $c->get(\App\Delivery\Contracts\GuestOrderRepositoryInterface::class),
            $c->get(\App\Delivery\Services\GuestPaymentService::class),
            $c->get(\App\Delivery\Services\OrderPlacementService::class),
            $c->get(\App\Delivery\Services\StageNotifier::class),
            // Pull fresh transfers (yesterday + today) into sepay_transactions.
            trim(Config::get('SEPAY_API_TOKEN')) === '' ? null : static function () use ($c): void {
                $now = new \DateTimeImmutable('now');
                $c->get(\App\Payday3\Contracts\SepaySyncServiceInterface::class)->sync(
                    \App\Payday3\Domain\DateRange::of($now->modify('-1 day')->format('Y-m-d'), $now->format('Y-m-d'))
                );
            },
            static fn(string $html) => $c->get(\App\Delivery\Contracts\GuestNotifierInterface::class)->toStaff($html),
            // Once per order: a marker file next to the other order caches.
            static function (int $id): bool {
                $mark = Config::privateDir('cache') . '/tma_stuck_' . $id . '.ok';
                return !is_file($mark) && @file_put_contents($mark, date('c')) !== false;
            },
        ),
    \App\Delivery\Http\OrderPageController::class => fn($c) =>
        new \App\Delivery\Http\OrderPageController(
            $c->get(\App\Delivery\Infrastructure\OrderAppConfig::class),
            $c->get(\App\Delivery\Services\GuestPaymentService::class),
        ),

    // ─── MCP (/mcp) — доступ к разделам сайта из Claude ─────────
    \App\Cashflow\Services\PosterHttp::class => fn() => new \App\Cashflow\Services\PosterHttp(Config::get('POSTER_API_TOKEN')),
    'mcp.base_url' => fn() => (string) preg_replace('#^http://#', 'https://', rtrim(Config::baseUrl(), '/')),
    // Чеки Poster без сессии сайта: у запроса MCP её нет.
    \App\Mcp\Tools\PaydayTools::CHECKS => fn($c) => new PosterCheckService(
        $c->get(PosterApiProviderInterface::class),
        $c->get(TelegramNotifierInterface::class),
        $c->get(LocalSettingsRepositoryInterface::class),
        new \App\Mcp\Tools\MemoryStore(),
        $c->get(\App\Payday3\Contracts\AuditLogInterface::class),
    ),
    \App\Mcp\Contracts\TokenRepositoryInterface::class => fn($c) => new \App\Mcp\Repositories\TokenRepository($c->get(Database::class)),
    \App\Mcp\Contracts\OAuthRepositoryInterface::class => fn($c) => new \App\Mcp\Repositories\OAuthRepository($c->get(Database::class)),
    \App\Mcp\Contracts\CallLogInterface::class => fn($c) => new \App\Mcp\Repositories\CallLogRepository($c->get(Database::class)),
    \App\Mcp\Services\SelfOrderService::class => fn($c) => new \App\Mcp\Services\SelfOrderService(
        $c->get(Database::class),
        $c->get(\App\Delivery\Services\OrderPlacementService::class),
    ),
    \App\Mcp\Contracts\StaffOrderContextInterface::class => fn($c) => new \App\Mcp\Services\StaffOrderContext($c->get(Database::class)),
    \App\Mcp\Services\StaffOrderService::class => fn($c) => new \App\Mcp\Services\StaffOrderService(
        $c->get(\App\Mcp\Contracts\StaffOrderContextInterface::class),
        $c->get(\App\Order\Contracts\OrdersServiceInterface::class),
        $c->get(\App\Order\Contracts\OpenChecksProviderInterface::class),
        $c->get(\App\Order\Contracts\PosterLocationProviderInterface::class),
        $c->get(\App\Order\Contracts\PosterMenuProviderInterface::class),
        $c->get(\App\Delivery\Contracts\GuestDirectoryInterface::class),
        $c->get(\App\Delivery\Contracts\PosterOrderFeedInterface::class),
        $c->get(PosterApiProviderInterface::class),
        $c->get(\App\Payday3\Contracts\NamedLockInterface::class),
    ),
    \App\Mcp\Services\ReservationLayoutReader::class => fn($c) => new \App\Mcp\Services\ReservationLayoutReader(
        $c->get(PosterApiProviderInterface::class),
        $c->get(Database::class),
        Config::get('POSTER_SPOT_ID'),
    ),
    \App\Roma\Model::class => fn($c) => new \App\Roma\Model(
        $c->get(PosterApiProviderInterface::class)->client(),
    ),
    \App\Employees\PosterWorkedHours::class => fn($c) => new \App\Employees\PosterWorkedHours(
        $c->get(PosterApiProviderInterface::class),
    ),
    \Banya\Model::class => function ($c): \Banya\Model {
        require_once __DIR__ . '/../../banya/Model.php';
        return new \Banya\Model($c->get(PosterApiProviderInterface::class)->client());
    },
    \ApiPosterZaparaModel::class => function ($c): \ApiPosterZaparaModel {
        require_once __DIR__ . '/../../api/poster/zapara/Model.php';
        return new \ApiPosterZaparaModel($c->get(PosterApiProviderInterface::class)->client());
    },
    // New MCP toolsets are registered here.
    \App\Mcp\Services\ToolRegistry::class => function ($c) {
        $services = static fn(string $id): object => $c->get($id);
        return new \App\Mcp\Services\ToolRegistry([
            new \App\Mcp\Tools\PaydayTools($services),
            new \App\Mcp\Tools\PaydayFinanceTools($services),
            new \App\Mcp\Tools\CashflowTools($services),
            new \App\Mcp\Tools\RomaTools($services),
            new \App\Mcp\Tools\BanyaTools($services),
            new \App\Mcp\Tools\ZaparaTools($services),
            new \App\Mcp\Tools\EmployeesTools($services),
            new \App\Mcp\Tools\OrderTools($services),
            new \App\Mcp\Tools\StopListTools($services),
            new \App\Mcp\Tools\MenuAdminTools($services),
            new \App\Mcp\Tools\ScheduleTools($services),
            new \App\Mcp\Tools\BloggerTools($services),
            new \App\Mcp\Tools\KitchenTools($services),
            new \App\Mcp\Tools\ReservationTools($services),
            new \App\Mcp\Tools\ReservationLayoutTools($services),
        ]);
    },
    \App\Mcp\Http\McpController::class => fn($c) => new \App\Mcp\Http\McpController(
        new \App\Mcp\Services\TokenAuthenticator(
            $c->get(\App\Mcp\Contracts\TokenRepositoryInterface::class),
        ),
        new \App\Mcp\Services\McpServer(
            $c->get(\App\Mcp\Services\ToolRegistry::class),
            $c->get(\App\Mcp\Contracts\CallLogInterface::class),
            $c->get(LoggerInterface::class),
        ),
        $c->get(LoggerInterface::class),
        $c->get('mcp.base_url'),
    ),
    \App\Mcp\Http\OAuthController::class => fn($c) => new \App\Mcp\Http\OAuthController(
        $c->get(\App\Mcp\Contracts\OAuthRepositoryInterface::class),
        $c->get(\App\Mcp\Contracts\TokenRepositoryInterface::class),
        $c->get('mcp.base_url'),
    ),
    \App\Mcp\Http\TokenPageController::class => fn($c) => new \App\Mcp\Http\TokenPageController(
        $c->get(\App\Mcp\Contracts\TokenRepositoryInterface::class),
        $c->get(\App\Mcp\Services\ToolRegistry::class),
        $c->get('mcp.base_url'),
    ),

    // The bot webhook also links Mini App guests who share their contact in
    // the chat. That part is optional: if it can't be built, bookings, afisha
    // and the rest of the bot keep working.
    \App\Controllers\WebhookController::class => function ($c) {
        $guests = null;
        try {
            $guests = $c->get(\App\Delivery\Services\GuestAccountService::class);
        } catch (\Throwable $e) {
            Logger::get()->warning('webhook: mini app guests unavailable', ['err' => $e->getMessage()]);
        }
        $intake = null;
        try {
            $intake = $c->get(\App\Delivery\Services\OrderIntake::class);
        } catch (\Throwable $e) {
            Logger::get()->warning('webhook: order intake unavailable', ['err' => $e->getMessage()]);
        }
        return new \App\Controllers\WebhookController(
            $c->get(Database::class),
            $c->get(TelegramBotClient::class),
            $c->get(LoggerInterface::class),
            $guests,
            $intake,
            new \App\ReceiptSupply\TelegramReceiptSupply($c->get(Database::class), $c->get(TelegramBotClient::class), $c->get(LoggerInterface::class)),
        );
    },
];
