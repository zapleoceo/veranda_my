<?php

declare(strict_types=1);

use App\Controllers\Auth\LoginController;
use App\Controllers\Auth\CallbackController;
use App\Payday3\Http\Payday3Controller;
use App\Payday3\Http\Actions\LinksAction;
use App\Payday3\Http\Actions\AutoLinkAction;
use App\Payday3\Http\Actions\ManualLinkAction;
use App\Payday3\Http\Actions\UnlinkAction;
use App\Payday3\Http\Actions\ClearLinksAction;
use App\Payday3\Http\Actions\ClearDayAction;
use App\Payday3\Http\Actions\SepaySyncAction;
use App\Payday3\Http\Actions\PosterSyncAction;
use App\Payday3\Http\Actions\OutAutoLinkAction;
use App\Payday3\Http\Actions\OutManualLinkAction;
use App\Payday3\Http\Actions\OutUnlinkAction;
use App\Payday3\Http\Actions\OutClearLinksAction;
use App\Payday3\Http\Actions\IncomeLinksController;
use App\Payday3\Http\Actions\MailHideAction;
use App\Payday3\Http\Actions\ActualBalanceAction;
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
use App\Payday3\Http\Actions\PosterTransactionCreateAction;
use App\Order\Http\NewOrderController;
use App\Order\Http\Actions\MenuAction              as NewOrderMenuAction;
use App\Order\Http\Actions\LocationsAction         as NewOrderLocationsAction;
use App\Order\Http\Actions\OpenChecksAction        as NewOrderOpenChecksAction;
use App\Order\Http\Actions\OrderCreateAction       as NewOrderCreateAction;
use App\Order\Http\Actions\OrderAppendAction       as NewOrderAppendAction;
use App\Order\Http\Middleware\CsrfMiddleware       as NewOrderCsrfMiddleware;
use App\OnlineOrder\Http\OnlineOrderController;
use App\OnlineOrder\Http\Actions\QuoteAction        as OnlineOrderQuoteAction;
use App\OnlineOrder\Http\Actions\OrderCreateAction  as OnlineOrderCreateAction;
use App\PosterApp\Http\PosterAppController;
use App\PosterApp\Http\Actions\WidgetLoginAction      as PosterAppLoginAction;
use App\PosterApp\Http\Actions\WidgetShiftStartAction as PosterAppShiftStartAction;
use App\PosterApp\Http\Actions\WidgetShiftEndAction   as PosterAppShiftEndAction;
use App\PosterApp\Http\Middleware\PosterOriginMiddleware;
use App\Controllers\StaticController;
use App\Controllers\WebhookController;
use App\Controllers\Admin\DashboardController;
use App\Controllers\Admin\SyncController;
use App\Controllers\Admin\TelegramAdminController;
use App\Controllers\Admin\MenuController;
use App\Controllers\Admin\AccessController;
use App\Controllers\Admin\ReservationsAdminController;
use App\Controllers\Admin\LogsController;
use App\Controllers\Admin\BloggersController;
use App\Bloggers\Http\BloggerCabinetController;
use App\Controllers\KitchenOnlineController;
use App\Controllers\RawdataController;
use App\Controllers\LinksController;
use App\Controllers\BanyaController;
use App\Controllers\RomaController;
use App\Controllers\ZaparaController;
use App\Controllers\EmployeesController;
use App\Schedule\Http\ScheduleController;
use App\Controllers\MenuPublicController;
use App\Controllers\Tr3Controller;
use App\Controllers\ReservationsController;
use App\Middleware\AuthMiddleware;
use App\Middleware\RequirePermission;
use App\Middleware\WebhookSecretMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/** @var App $app */

// Root: админ → /admin, гость → главная на языке браузера (/en/, /ru/, /vi/).
$app->get('/', function ($req, $res) {
    // The bot's Main Mini App (BotFather) points at the site root. A launch
    // with a start parameter — t.me/<bot>?startapp=stoplist, order_<id> —
    // belongs to the Mini App: hand it over. The browser keeps the
    // #tgWebAppData fragment across the redirect, so Telegram's launch data
    // (and the start parameter inside it) reach /order/ intact.
    $start = (string)($req->getQueryParams()['tgWebAppStartParam'] ?? '');
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $start)) {
        return $res->withHeader('Location', '/order/?tgWebAppStartParam=' . $start)
            ->withHeader('Cache-Control', 'no-store')->withStatus(302);
    }
    if (!empty($_SESSION['user_email'])) {
        return $res->withHeader('Location', '/admin')->withStatus(302);
    }
    $lang = \App\Home\I18n\Locale::detect();
    return $res->withHeader('Location', '/' . $lang . '/')->withStatus(302);
});

// Auth
$app->get('/login', [LoginController::class, 'show']);
$app->post('/login', [LoginController::class, 'handle']);
$app->get('/auth/callback', [CallbackController::class, 'handle']);
$app->get('/logout', [LoginController::class, 'logout']);

// Legacy URL aliases — the .php files were deleted; nginx try_files falls
// through to public/index.php (Slim) which catches these. Google OAuth is
// still configured with GOOGLE_REDIRECT_URI=/auth_callback.php in .env, so
// the callback alias is a hard requirement until the Google Cloud Console
// redirect URI is updated.
$app->get('/login.php',         [LoginController::class, 'show']);
$app->get('/logout.php',        [LoginController::class, 'logout']);
$app->get('/auth_callback.php', [CallbackController::class, 'handle']);

// Legacy /dashboard, /dashboard/, /dashboard.php → /admin (DashboardController
// inside the Admin group renders the same kitchen-stats chart via layout.php
// with sidebar). Пересинк кухни за период: POST /rawdata/ с полем resync=1
// (право admin) или /admin/sync.
$app->get('/dashboard',     function ($req, $res) { return $res->withHeader('Location', '/admin')->withStatus(302); });
$app->get('/dashboard/',    function ($req, $res) { return $res->withHeader('Location', '/admin')->withStatus(302); });
$app->get('/dashboard.php', function ($req, $res) { return $res->withHeader('Location', '/admin')->withStatus(302); });

// Telegram webhook (Telegram bot POSTs here; WA bridge uses GET/POST with ?wa_event=).
// .php alias keeps any legacy bot registrations working — nginx serves the
// /telegram_webhook.php shim at the document root, which delegates to Slim,
// and the second route here catches the rewritten request.
$app->map(['GET', 'POST'], '/telegram_webhook', [WebhookController::class, 'handle'])
    ->add(WebhookSecretMiddleware::class);
$app->map(['GET', 'POST'], '/telegram_webhook.php', [WebhookController::class, 'handle'])
    ->add(WebhookSecretMiddleware::class);

// @Veranda_aibot — черновики расходов «Инвесторы» в Poster. Свой секрет (AIBOT_WEBHOOK_SECRET).
$app->post('/aibot_webhook', [\App\AiBot\AiBotWebhookController::class, 'handle'])
    ->add('aibot.webhook_secret');

// Admin panel (protected by session auth).
// Both /admin and /admin/ render the dashboard. We cannot 301 /admin/ → /admin
// because Apache mod_dir auto-redirects /admin → /admin/ (admin/ is a real
// directory), producing a redirect loop. Instead make both URLs alias the
// same controller.
$app->get('/admin/', [DashboardController::class, 'index'])
    ->add(AuthMiddleware::class);
// Права на страницы админки. До этого вся группа была закрыта ТОЛЬКО
// AuthMiddleware (=любой залогиненный сотрудник), а проверка прав была лишь
// в одном контроллере из восьми — BloggersController. В проде это означало,
// что все 8 обычных сотрудников имели доступ к запуску скриптов (/admin/sync),
// чтению логов и настройкам Telegram-бота.
//
// Ключ выбираем по смыслу страницы, а не «admin на всё подряд»:
//   • sync / telegram / menu / logs — чисто административные операции;
//   • reservations — рабочий инструмент, у него есть свой ключ `reservations`;
//   • bloggers — гейт уже стоит внутри контроллера;
//   • access — гейт внутри контроллера (там же правится выдача прав).
//
// Дашборд намеренно БЕЗ гейта: это страница приземления после логина
// (CallbackController: $next = '/admin'), а права `dashboard` в проде нет у
// 5 сотрудников из 10. Гейт здесь означал бы 403 сразу после входа для
// половины персонала — при том, что сама страница лишь показывает сводку,
// а опасные действия закрыты выше. Ссылки, на которые прав нет, сайдбар и
// так не показывает.
$app->group('/admin', function (RouteCollectorProxy $group) {
    $group->get('', [DashboardController::class, 'index']);
    $group->map(['GET', 'POST'], '/sync', [SyncController::class, 'index'])
        ->add(RequirePermission::for('admin'));
    $group->post('/sync/start', [SyncController::class, 'start'])
        ->add(RequirePermission::for('admin'));
    $group->map(['GET', 'POST'], '/telegram', [TelegramAdminController::class, 'index'])
        ->add(RequirePermission::for('admin'));
    $group->map(['GET', 'POST'], '/payments', [\App\Controllers\Admin\PaymentsAdminController::class, 'index'])
        ->add(RequirePermission::for('admin'));
    $group->map(['GET', 'POST'], '/menu', [MenuController::class, 'index'])
        ->add(RequirePermission::for('admin'));
    $group->map(['GET', 'POST'], '/access', [AccessController::class, 'index']);
    // Личные токены MCP: страница любого сотрудника, чужие видит только admin.
    $group->map(['GET', 'POST'], '/mcp', [\App\Mcp\Http\TokenPageController::class, 'index']);
    $group->map(['GET', 'POST'], '/bloggers', [BloggersController::class, 'index']);
    $group->map(['GET', 'POST'], '/reservations', [ReservationsAdminController::class, 'index'])
        ->add(RequirePermission::for('reservations'));
    $group->map(['GET', 'POST'], '/logs', [LogsController::class, 'index'])
        ->add(RequirePermission::for('admin'));
})->add(AuthMiddleware::class);

$app->get('/supplies/{kind:receipt|poster}/{id:[0-9]+}', [\App\ReceiptSupply\SupplyPage::class, 'show'])
    ->add(RequirePermission::for('telegram_supply'))
    ->add(AuthMiddleware::class);

// MCP — доступ к Веранде из Claude. /mcp проверяет личный токен сам, без сессии
// и CSRF; права берутся из /admin/access на каждый запрос. OAuth — вход для
// программ, куда токен вставить нельзя. Описание: src/Mcp/README.md.
$app->map(['GET', 'POST', 'DELETE'], '/mcp', [\App\Mcp\Http\McpController::class, 'handle']);
$app->get('/.well-known/oauth-protected-resource[/mcp]', [\App\Mcp\Http\OAuthController::class, 'resource']);
$app->get('/.well-known/oauth-authorization-server', [\App\Mcp\Http\OAuthController::class, 'server']);
$app->post('/mcp/oauth/register', [\App\Mcp\Http\OAuthController::class, 'register']);
$app->post('/mcp/oauth/token', [\App\Mcp\Http\OAuthController::class, 'token']);
$app->map(['GET', 'POST'], '/mcp/oauth/authorize', [\App\Mcp\Http\OAuthController::class, 'authorize'])
    ->add(AuthMiddleware::class);

// Phase 4: staff-facing modules (auth-protected). Patterns accept the
// trailing slash variant ([/]) too so direct .htaccess hits delegated
// through <module>/index.php → public/index.php resolve here and render
// via layout.php (with sidebar) instead of legacy view.php standalone.
$app->map(['GET', 'POST'], '/kitchen_online[/]', [KitchenOnlineController::class, 'index'])
    ->add(AuthMiddleware::class);
$app->map(['GET', 'POST'], '/rawdata[/]', [RawdataController::class, 'index'])
    ->add(AuthMiddleware::class);
$app->map(['GET', 'POST'], '/banya[/]', [BanyaController::class, 'index'])
    ->add(AuthMiddleware::class);
$app->map(['GET', 'POST'], '/roma[/]', [RomaController::class, 'index'])
    ->add(AuthMiddleware::class);
$app->map(['GET', 'POST'], '/zapara[/]', [ZaparaController::class, 'index'])
    ->add(AuthMiddleware::class);
$app->map(['GET', 'POST'], '/employees[/]', [EmployeesController::class, 'index'])
    ->add(AuthMiddleware::class);
// Public read-only view of a named version — no auth (anyone with the
// share-code URL can view). MUST be declared BEFORE the auth-protected
// /schedule route so Slim matches the specific path first.
$app->get('/schedule/v/{code:[A-Za-z0-9_-]+}', [ScheduleController::class, 'publicVersion']);

$app->map(['GET', 'POST'], '/schedule[/]', [ScheduleController::class, 'index'])
    ->add(AuthMiddleware::class);

// Phase 5: public home page (preview).
// Self-contained module in /home/index.php (same pattern as /links).
// Корневой / пока продолжает 302 на /links — переключим на /home
// только после того, как разметка будет принята.
$homeAction = function ($req, $res) {
    ob_start();
    require __DIR__ . '/../../home/index.php';
    $html = (string)ob_get_clean();
    $res->getBody()->write($html);
    return $res->withHeader('Content-Type', 'text/html; charset=utf-8');
};
$app->get('/home',  $homeAction);
$app->get('/home/', $homeAction);

// Phase 4: public links landing + menu
$app->get('/links', [LinksController::class, 'index']);
$app->get('/links/', function ($req, $res) { return $res->withHeader('Location', '/links')->withStatus(301); });
$app->get('/links/menu', [MenuPublicController::class, 'show']);
$app->get('/links/menu.php', [MenuPublicController::class, 'show']);
// menu-beta удалён → 301 на /links/menu. Бесрасширенную форму ловит этот Slim-роут;
// /links/menu-beta.php редиректит сам файл-заглушка links/menu-beta.php (nginx отдаёт
// отсутствующие .php как 404, не доводя до Slim).
$app->get('/links/menu-beta', function ($req, $res) { return $res->withHeader('Location', '/links/menu')->withStatus(301); });
$app->get('/menu', [MenuPublicController::class, 'show']);

// Phase 4: tr3 (public booking widget)
$app->get('/tr3/', function ($req, $res) { return $res->withHeader('Location', '/tr3')->withStatus(301); });
$app->get('/tr3', [Tr3Controller::class, 'index']);
$app->map(['GET', 'POST'], '/tr3/api',     [Tr3Controller::class, 'api']);
$app->map(['GET', 'POST'], '/tr3/api.php', [Tr3Controller::class, 'api']);

// Blogger cabinet — PUBLIC mobile page at /bloggers (own session realm, no
// AuthMiddleware; the controller checks $_SESSION['blogger_client_id'] itself).
$app->map(['GET', 'POST'], '/bloggers[/]', [BloggerCabinetController::class, 'index']);
$app->get('/bloggers/logout', [BloggerCabinetController::class, 'logout']);

// Ежемесячный отчёт бани для cron на сервере Веры (→ Telegram «Веранда и Баня»).
// Без сессии: доступ только по X-Report-Secret == BANYA_REPORT_SECRET.
$app->get('/internal/banya-month-summary', [\App\Controllers\BanyaReportController::class, 'monthSummary']);

// Phase 4: reservations. Право `reservations` (или admin) — на страницу и на
// каждое её действие; проверки внутри контроллера сужают отдельные действия.
$app->map(['GET', 'POST'], '/reservations[/]', [ReservationsController::class, 'index'])
    ->add(RequirePermission::for('reservations'))
    ->add(AuthMiddleware::class);

// Финансовый отчёт (P&L) — живая выручка/расходы из Poster. Право `cashflow`
// (доступ Маша/Ли/Дима). Гейт на роут — как у payday3, а контроллер дублирует
// проверку при рендере.
$app->map(['GET'], '/cashflowreport[/]', [\App\Cashflow\Http\CashflowController::class, 'index'])
    ->add(RequirePermission::for('cashflow'))
    ->add(AuthMiddleware::class);

// Phase 6: payday3 — clean Slim-native rebuild of payday2 (SOLID/DRY).
// Browser-facing render + REST API under /payday3/api/*. Each AJAX endpoint
// is a single-action class (one responsibility per file).
$app->group('/payday3', function (RouteCollectorProxy $g) {
    $g->get('[/]', [Payday3Controller::class, 'index']);
    $g->group('/api', function (RouteCollectorProxy $api) {
        $api->get(   '/links',                                       LinksAction::class);
        $api->post(  '/links/auto',                                  AutoLinkAction::class);
        $api->post(  '/links/manual',                                ManualLinkAction::class);
        $api->post(  '/links/clear',                                 ClearLinksAction::class);
        $api->delete('/links/{sepayId:[0-9]+}/{posterId:[0-9]+}',    UnlinkAction::class);
        $api->post(  '/day/clear',                                   ClearDayAction::class);
        $api->post(  '/sepay/sync',                                  SepaySyncAction::class);
        $api->post(  '/sepay/hide',                                  \App\Payday3\Http\Actions\SepayHideAction::class);
        $api->post(  '/poster/sync',                                 PosterSyncAction::class);
        // OUT-direction reconciliation (BIDV mail ↔ Poster finance).
        // /out/mail + /out/finance + /out/links are fan-out endpoints
        // the front-end calls in parallel.
        $api->get(   '/out/mail',                                    \App\Payday3\Http\Actions\OutMailAction::class);
        $api->get(   '/out/finance',                                 \App\Payday3\Http\Actions\OutFinanceAction::class);
        $api->get(   '/out/links',                                   \App\Payday3\Http\Actions\OutLinksAction::class);
        $api->post(  '/out/links/auto',                              OutAutoLinkAction::class);
        $api->post(  '/out/links/manual',                            OutManualLinkAction::class);
        $api->post(  '/out/links/clear',                             OutClearLinksAction::class);
        $api->delete('/out/links/{mailUid:[0-9]+}/{financeId:[0-9]+}', OutUnlinkAction::class);
        // Incoming bank row ↔ Poster finance income (money without a check).
        $api->get(   '/income-links',                                [IncomeLinksController::class, 'list']);
        $api->post(  '/income-links/auto',                           [IncomeLinksController::class, 'auto']);
        $api->post(  '/income-links/manual',                         [IncomeLinksController::class, 'manual']);
        $api->post(  '/income-links/clear',                          [IncomeLinksController::class, 'clear']);
        $api->delete('/income-links/{sepayId:[0-9]+}/{financeId:[0-9]+}', [IncomeLinksController::class, 'unlink']);
        $api->post(  '/out/mail/hide',                               MailHideAction::class);
        // Actual balances — Phase 8 footer card.
        $api->get(   '/balances',                                    ActualBalanceAction::class);
        $api->post(  '/balances',                                    ActualBalanceAction::class);
        // Send a screenshot of the balance card to Telegram (sendPhoto).
        $api->post(  '/balances/telegram',                           BalanceScreenshotAction::class);
        // Saved screenshots: list for the bottom gallery, and the image files.
        $api->get(   '/balances/shots',                              BalanceShotsAction::class);
        $api->get(   '/balances/shots/{name:[0-9]{8}_[0-9]{6}_(?:[0-9]{6}_)?[0-9a-f]{6}\.(?:jpg|png)}', BalanceShotFileAction::class);
        // UPLD: push Факт.−Poster delta as a finance.createTransactions
        // correction. Two-step: plan returns a nonce + preview, commit
        // validates the nonce (<5 min TTL) and fires the API call.
        $api->post(  '/balances/sync/plan',                          BalanceSyncPlanAction::class);
        $api->post(  '/balances/sync/commit',                        BalanceSyncCommitAction::class);
        // Poster integrations — replaces /payday2/?ajax=kashshift/supplies/poster_check_*
        $api->get(   '/poster/cashshifts',                           PosterCashShiftListAction::class);
        $api->get(   '/poster/cashshifts/{shiftId:[A-Za-z0-9_-]+}',  PosterCashShiftDetailAction::class);
        $api->get(   '/poster/supplies',                             PosterSuppliesListAction::class);
        $api->post(  '/poster/supplies/account',                     PosterSupplyChangeAccountAction::class);
        $api->get(   '/poster/checks',                               PosterCheckListAction::class);
        $api->get(   '/poster/checks/find',                          PosterCheckFindAction::class);
        $api->delete('/poster/checks/{id:[0-9]+}',                   PosterCheckRemoveAction::class);
        // Итоговый баланс — Poster live snapshot for the 3 configured accounts.
        $api->get(   '/poster/balances',                             PosterBalanceSnapshotAction::class);
        // Lookups for dropdowns (employees, finance accounts/categories).
        $api->get(   '/poster/employees',                            PosterEmployeesAction::class);
        $api->get(   '/poster/finance/accounts',                     PosterFinanceAccountsAction::class);
        $api->get(   '/poster/finance/categories',                   PosterFinanceCategoriesAction::class);
        // "+" button on OUT-mail rows → create a Poster finance tx
        // (income / expense / transfer). Direct port of payday2's
        // ?ajax=create_poster_transaction.
        $api->post(  '/poster/finance/transactions',                 PosterTransactionCreateAction::class);
        // Settings (replaces /payday2/?ajax=save_local_config).
        $api->get(   '/settings',                                    SettingsAction::class);
        $api->post(  '/settings',                                    SettingsAction::class);
        // Full IN-mode snapshot for client-side re-render (after sync / clearDay).
        $api->get(   '/data',                                        InDataAction::class);
        // Финансовые транзакции (Vietnam + Tips) card.
        $api->get(   '/finance/transfers',                           FinanceTransfersAction::class);
        $api->post(  '/finance/transfers/create',                    \App\Payday3\Http\Actions\FinanceTransferCreateAction::class);
    })
        // CSRF: every non-GET call must echo the per-session token from the
        // page bootstrap (X-CSRF-Token) and come from our own origin.
        // SameSite=Lax alone doesn't stop same-site pages (/onlineorder…).
        ->add(\App\Middleware\CsrfGuard::payday3());
})
    // Право `payday` проверялось ТОЛЬКО при рендере страницы, а все 38
    // эндпоинтов /payday3/api/* оставались открытыми любому залогиненному
    // сотруднику — включая POST /api/poster/finance/transactions, который
    // создаёт реальную проводку в Poster, и /day/clear. Гейт на всю группу
    // закрывает их разом и не даст забыть проверку в новом action'е.
    // Легитимного доступа никто не теряет: страница payday3 и так требует
    // это право, то есть все её пользователи им уже обладают.
    ->add(RequirePermission::for('payday'))
    ->add(AuthMiddleware::class);

// The stop list lives in the Mini App now; old links open it there.
$app->get('/delivery-manager[/]', [\App\Delivery\Http\DishStopController::class,'page']);

// /neworder — Manager Order. Session authentication and the separately
// assigned neworder permission cover the page and every API endpoint.
// Mutations additionally retain CSRF and Origin protection.
$app->group('/neworder', function (RouteCollectorProxy $g) {
    $g->get('[/]', [NewOrderController::class, 'index']);
    $g->group('/api', function (RouteCollectorProxy $api) {
        // GETs are read-only Poster proxies — no mutation guard.
        $api->get('/menu',         NewOrderMenuAction::class);
        $api->get('/locations',    NewOrderLocationsAction::class);
        $api->get('/open-checks',  NewOrderOpenChecksAction::class);
        // POSTs go through CsrfMiddleware (token + origin check).
        $api->post('/orders',          NewOrderCreateAction::class)->add(NewOrderCsrfMiddleware::class);
        $api->post('/orders/append',   NewOrderAppendAction::class)->add(NewOrderCsrfMiddleware::class);
    });
})->add(RequirePermission::for('neworder'))->add(AuthMiddleware::class);
$app->get('/neworder/assets/{file:.+}', [StaticController::class, 'neworderAssets']);

// /onlineorder — PUBLIC customer-facing delivery checkout (no auth by
// design: customers order food). Reads are open; both mutations go
// through the same CSRF + origin guard as /neworder, plus a session
// submit-throttle and honeypot inside OrderCreateAction. The menu
// endpoint reuses the /neworder MenuAction — identical live Poster
// snapshot, one implementation (DRY).
$app->group('/onlineorder', function (RouteCollectorProxy $g) {
    $g->get('[/]', [OnlineOrderController::class, 'index']);
    $g->group('/api', function (RouteCollectorProxy $api) {
        $api->get('/menu',    NewOrderMenuAction::class);
        $api->post('/quote',  OnlineOrderQuoteAction::class)->add(NewOrderCsrfMiddleware::class);
        $api->post('/orders', OnlineOrderCreateAction::class)->add(NewOrderCsrfMiddleware::class);
    });
});
$app->get('/onlineorder/assets/{file:.+}', [StaticController::class, 'onlineorderAssets']);

// /order — guest Telegram Mini App (menu, checkout, QR payment, live
// order tracking, history, profile). The page is public; every API call
// is authenticated by Telegram's signed initData (TelegramAuthMiddleware),
// stateless — Telegram Web runs Mini Apps in a third-party iframe.
$app->get('/order[/]', [\App\Delivery\Http\OrderPageController::class, 'index']);
// The VietQR code as PNG (built here; img.vietqr.io serves SVG now).
$app->get('/order/qr.png', [\App\Delivery\Http\OrderPageController::class, 'qr']);
$app->group('/order/api', function (RouteCollectorProxy $api) {
    $api->get('/session',            [\App\Delivery\Http\OrderApiController::class, 'session']);
    $api->post('/contact',           [\App\Delivery\Http\OrderApiController::class, 'contact']);
    $api->get('/menu',               [\App\Delivery\Http\OrderApiController::class, 'menu']);
    $api->post('/quote',             [\App\Delivery\Http\OrderApiController::class, 'quote']);
    $api->post('/locate',            [\App\Delivery\Http\OrderApiController::class, 'locate']);
    $api->delete('/addresses/{id:[0-9]+}', [\App\Delivery\Http\OrderApiController::class, 'removeAddress']);
    $api->get('/orders',             [\App\Delivery\Http\OrderApiController::class, 'index']);
    $api->post('/orders',            [\App\Delivery\Http\OrderApiController::class, 'create']);
    $api->get('/orders/{id:[0-9]+}', [\App\Delivery\Http\OrderApiController::class, 'show']);
    $api->post('/orders/{id:[0-9]+}/check-payment', [\App\Delivery\Http\OrderApiController::class, 'checkPayment']);
    $api->post('/orders/{id:[0-9]+}/cancel', [\App\Delivery\Http\OrderApiController::class, 'cancel']);
    $api->post('/profile',           [\App\Delivery\Http\OrderApiController::class, 'profile']);
    // Staff stop list (right «Стоп-лист» in /admin/access).
    $api->get('/stops',              [\App\Delivery\Http\StopListController::class, 'index']);
    $api->get('/stops/history',      [\App\Delivery\Http\StopListController::class, 'history']);
    $api->post('/stops',             [\App\Delivery\Http\StopListController::class, 'create']);
    $api->post('/stops/{id:[0-9]+}/date', [\App\Delivery\Http\StopListController::class, 'changeDate']);
    $api->post('/stops/{id:[0-9]+}/end', [\App\Delivery\Http\StopListController::class, 'end']);
})->add(\App\Delivery\Http\TelegramAuthMiddleware::class);
$app->get('/order/assets/{file:.+}', [StaticController::class, 'orderAssets']);

// /poster-app — JS widget Poster loads inside the POS iframe.
// GET renders the page; POSTs accept events from the widget. Each
// mutation is wrapped in PosterOriginMiddleware which restricts
// Origin/Referer to *.joinposter.com (and our own host for testing).
$app->group('/poster-app', function (RouteCollectorProxy $g) {
    $g->get('[/]', [PosterAppController::class, 'index']);
    $g->group('/api', function (RouteCollectorProxy $api) {
        $api->post('/login',       PosterAppLoginAction::class)->add(PosterOriginMiddleware::class);
        $api->post('/shift-start', PosterAppShiftStartAction::class)->add(PosterOriginMiddleware::class);
        $api->post('/shift-end',   PosterAppShiftEndAction::class)->add(PosterOriginMiddleware::class);
    });
});
$app->get('/poster-app/assets/{file:.+}', [StaticController::class, 'posterAppAssets']);

// Static assets from directories outside public/
$app->get('/assets/{file:.+}',              [StaticController::class, 'globalAssets']);
$app->get('/tr3/assets/{file:.+}',          [StaticController::class, 'tr3Assets']);
$app->get('/links/{file:.+}',               [StaticController::class, 'linksStatic']);
$app->get('/reservations/assets/{file:.+}', [StaticController::class, 'reservationsAssets']);
$app->get('/reservations/{file:[\w.-]+}',   [StaticController::class, 'reservationsRoot']);
$app->get('/payday3/assets/{file:.+}',      [StaticController::class, 'payday3Assets']);
$app->get('/schedule/assets/{file:.+}',     [StaticController::class, 'scheduleAssets']);
$app->get('/banya/{file:[\w.-]+}',          [StaticController::class, 'banyaStatic']);
$app->get('/roma/{file:[\w.-]+}',           [StaticController::class, 'romaStatic']);
$app->get('/employees/{file:[\w.-]+}',      [StaticController::class, 'employeesStatic']);
