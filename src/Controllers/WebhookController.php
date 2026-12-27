<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Actions\ActionContext;
use App\Actions\AfishaUndoAction;
use App\Actions\ActionInterface;
use App\Actions\IgnoreItemAction;
use App\Actions\IgnoreTxAction;
use App\Actions\VdeclineAction;
use App\Actions\VposterAction;
use App\Actions\VposterCancelAction;
use App\Actions\VposterFixAction;
use App\Actions\VrestoreAction;
use App\Afisha\AfishaStore;
use App\Afisha\AfishaUpdater;
use App\Delivery\Services\GuestAccountService;
use App\Infrastructure\AiBrokerClient;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Infrastructure\TelegramBotClient;
use App\Infrastructure\TelegramRoutes;
use App\ReceiptSupply\TelegramReceiptSupply;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

class WebhookController
{
    private const ACTION_MAP = [
        'ignore_item'    => IgnoreItemAction::class,
        'ignore_tx'      => IgnoreTxAction::class,
        'vposter'        => VposterAction::class,
        'vdecline'       => VdeclineAction::class,
        'vrestore'       => VrestoreAction::class,
        'vposter_fix'    => VposterFixAction::class,
        'vposter_cancel' => VposterCancelAction::class,
        'afisha_undo'    => AfishaUndoAction::class,
    ];

    private const POSTER_ACTIONS = ['vposter', 'vdecline', 'vrestore', 'vposter_fix', 'vposter_cancel'];
    private const IGNORE_ACTIONS = ['ignore_item', 'ignore_tx'];

    // Friendly Russian label per action group — shown in denial popups so the
    // user understands which checkbox in /admin/access needs to be ticked.
    // Mirrors src/Controllers/Admin/AccessController::PERMISSION_KEYS.
    private const ACTION_PERMISSION_LABEL = [
        'ignore_item'    => 'Игнор + ✅ Принято',
        'ignore_tx'      => 'Игнор + ✅ Принято',
        'vposter'        => 'Кнопка «Бронь в Постере»',
        'vdecline'       => 'Кнопка «Бронь в Постере»',
        'vrestore'       => 'Кнопка «Бронь в Постере»',
        'vposter_fix'    => 'Кнопка «Бронь в Постере»',
        'vposter_cancel' => 'Кнопка «Бронь в Постере»',
    ];

    public function __construct(
        private Database $db,
        private TelegramBotClient $bot,
        private LoggerInterface $logger,
        private ?GuestAccountService $guests = null,
        private ?\App\Delivery\Services\OrderIntake $intake = null,
        private ?TelegramReceiptSupply $receiptSupply = null,
    ) {}

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $waEvent = strtolower(trim((string) ($request->getQueryParams()['wa_event'] ?? '')));
        if ($waEvent !== '') {
            return (new WaEventHandler($this->db, $this->bot))->handle($request, $response, $waEvent);
        }

        $rawBody = (string) $request->getBody();
        $update  = json_decode($rawBody, true) ?? [];

        // Top-level audit: what kind of update arrived. Helps diagnose
        // "bot doesn't react" — we can tell if Telegram is hitting us at
        // all and which keys the update contains.
        $updateKeys = array_diff(array_keys($update), ['update_id']);
        $this->logger->info('webhook.update', [
            'update_id' => $update['update_id'] ?? null,
            'keys'      => array_values($updateKeys),
            'body_len'  => strlen($rawBody),
        ]);

        if (!empty($update['message'])) {
            if ($this->receiptSupply?->receive((array) $update['message'])) {
                $response->getBody()->write('ok');
                return $response;
            }
            return $this->_handleMessage($response, (array) $update['message']);
        }

        // Правка анонса в группе — тоже повод пересобрать афишу сайта.
        if (!empty($update['edited_message'])) {
            if (!$this->receiptSupply?->receive((array) $update['edited_message'], edited: true)) {
                $this->_maybeUpdateAfisha((array) $update['edited_message']);
            }
            $response->getBody()->write('ok');
            return $response;
        }

        if (!empty($update['callback_query'])) {
            if ($this->receiptSupply?->callback((array) $update['callback_query'])) {
                $response->getBody()->write('ok');
                return $response;
            }
            return $this->_handleCallbackQuery($response, (array) $update['callback_query']);
        }

        // Any other update type (edited_message, my_chat_member,
        // message_reaction…) — log so we know what to add support for.
        if (!empty($updateKeys)) {
            $this->logger->info('webhook.update.unhandled', ['keys' => array_values($updateKeys)]);
        }

        $response->getBody()->write('ok');
        return $response;
    }

    private function _handleMessage(ResponseInterface $response, array $msg): ResponseInterface
    {
        $chat   = is_array($msg['chat'] ?? null) ? $msg['chat'] : [];
        $chatId = (string) ($chat['id'] ?? '');
        $text   = trim((string) ($msg['text'] ?? ''));
        $cmd    = strtolower((string) preg_replace('/\s+.*/', '', $text));

        // Log every incoming text so /start delivery is traceable.
        $this->_maybeUpdateAfisha($msg);

        $this->logger->info('webhook.message', [
            'chat'    => $chatId,
            'type'    => $chat['type'] ?? null,
            'user'    => $msg['from']['username'] ?? null,
            'cmd'     => $cmd,
            'text_len' => strlen($text),
        ]);

        // Mini App login fallback: the guest shared their own contact in the
        // bot chat (the signed requestContact() path covers most clients).
        if (is_array($msg['contact'] ?? null) && ($chat['type'] ?? '') === 'private' && $chatId !== '') {
            $this->_handleGuestContact($chatId, (array) ($msg['from'] ?? []), $msg['contact']);
            $response->getBody()->write('ok');
            return $response;
        }

        if ($cmd === '/start' && $chatId !== '' && ($chat['type'] ?? '') === 'private') {
            if (preg_match('/^\/start(?:@\w+)?\s+([a-f0-9]{8,40})$/i', $text, $m)) {
                $this->_handleReservationStart($chatId, strtolower($m[1]), $msg['from'] ?? []);
                $response->getBody()->write('ok');
                return $response;
            }
            // Mini App login fallback: «send my number» from the bot chat.
            if (preg_match('/^\/start(?:@\w+)?\s+phone$/i', $text)) {
                $this->bot->withChatId($chatId)->sendContactRequest(
                    'Нажмите кнопку ниже: Telegram отправит ваш номер, и мы найдём вашу карту гостя Veranda.',
                    '📱 Отправить мой номер'
                );
                $response->getBody()->write('ok');
                return $response;
            }
            $this->bot->withChatId($chatId)->sendMessageWithKeyboard(
                "Veranda · доставка и самовывоз\nМеню, оплата по QR и статус заказа — в одном окне.",
                [[['text' => '🍽 Открыть меню и заказать', 'web_app' => ['url' => Config::baseUrl() . '/order/']]],
                 [['text' => '📍 Как добраться', 'url' => 'https://maps.app.goo.gl/wM9MMAGJjxUppDgR9']]]
            );
        } elseif (in_array($cmd, ['/start', '/menu'], true) && $chatId !== '' && ($chat['type'] ?? '') !== 'private') {
            $this->bot->withChatId($chatId)->sendMessage('Напиши мне в личку: @VerandamyBot');
        }

        $response->getBody()->write('ok');
        return $response;
    }

    private function _handleGuestContact(string $chatId, array $from, array $contact): void
    {
        if ($this->guests === null) return;
        $bot = $this->bot->withChatId($chatId);
        if ((int) ($contact['user_id'] ?? 0) !== (int) ($from['id'] ?? -1)) {
            $bot->sendMessage('Чтобы войти, поделитесь своим номером кнопкой в приложении Veranda.');
            return;
        }
        try {
            $profile = $this->guests->linkFromBot($from, $contact);
        } catch (\Throwable $e) {
            $this->logger->warning('webhook.guest_contact.failed', ['err' => $e->getMessage()]);
            $bot->sendMessage('Не получилось найти карту гостя, попробуйте ещё раз через минуту.');
            return;
        }
        if ($profile === null) return;
        $discount = $profile->discountPct();
        $bot->sendMessageWithKeyboard(
            'Номер подтверждён.' . ($discount > 0
                ? ' Ваша скидка гостя: ' . rtrim(rtrim(number_format($discount, 2, '.', ''), '0'), '.') . '%.'
                : ''),
            [[['text' => 'Открыть заказ', 'web_app' => ['url' => Config::baseUrl() . '/order/']]]]
        );
    }

    private function _handleReservationStart(string $chatId, string $code, array $from): void
    {
        $t   = $this->db->t('table_reservation_tg_states');
        $row = $this->db->query(
            "SELECT code, payload_json FROM {$t} WHERE code = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1",
            [$code]
        )->fetch();

        if (!is_array($row) || empty($row['code'])) {
            // Code unknown or already used or expired (>30 min). Tell the
            // user instead of silently dropping the /start; previously the
            // bot looked dead.
            $this->logger->info('webhook.reservation_start.code_miss', [
                'code' => $code,
                'chat' => $chatId,
                'user' => $from['username'] ?? null,
            ]);
            $this->bot->withChatId($chatId)->sendMessage(
                'Ссылка для подтверждения устарела или уже использована. Открой бронирование ещё раз на сайте и нажми кнопку Telegram заново.'
            );
            return;
        }

        $tgUserId  = (int) ($from['id'] ?? 0);
        $tgUsername = ltrim(strtolower(trim((string) ($from['username'] ?? ''))), '@');
        $tgName    = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));

        if ($tgUserId > 0 || $tgUsername !== '' || $tgName !== '') {
            $this->db->query(
                "UPDATE {$t} SET tg_user_id = NULLIF(?,0), tg_username = NULLIF(?,''), tg_name = NULLIF(?,'') WHERE code = ?",
                [$tgUserId, $tgUsername, $tgName, $code]
            );
        }

        $payload    = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        $sourcePage = is_array($payload) && !empty($payload['source_page']) ? $payload['source_page'] : 'Tr2.php';
        $returnUrl  = Config::baseUrl() . '/' . ltrim($sourcePage, '/') . '?tg_state=' . rawurlencode($code);

        $msgId = $this->bot->withChatId($chatId)->sendMessageWithKeyboard(
            "Аккаунт подтвержден.\nНажми кнопку ниже, чтобы завершить бронирование:",
            [[['text' => 'Завершить бронирование', 'url' => $returnUrl]]]
        );

        if ($msgId > 0) {
            $this->db->query(
                "UPDATE {$t} SET return_sent_at = ?, return_msg_id = NULLIF(?,0) WHERE code = ?",
                [date('Y-m-d H:i:s'), $msgId, $code]
            );
        }
    }

    private function _handleCallbackQuery(ResponseInterface $response, array $callback): ResponseInterface
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $data       = (string) ($callback['data'] ?? '');
        $message    = is_array($callback['message'] ?? null) ? $callback['message'] : [];
        $messageId  = (int) ($message['message_id'] ?? 0);
        $chatId     = (string) ($message['chat']['id'] ?? '');
        $from       = is_array($callback['from'] ?? null) ? $callback['from'] : [];
        $username   = ltrim(strtolower(trim((string) ($from['username'] ?? ''))), '@');
        $actorName  = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) ?: ($username ?: 'unknown');

        // Log every callback at INFO so the operator can trace exactly what
        // arrived (who clicked, what data, on which message) without having
        // to enable debug logging.
        $this->logger->info('webhook.callback', [
            'data'    => $data,
            'chat'    => $chatId,
            'msg_id'  => $messageId,
            'user'    => $username,
            'name'    => $actorName,
        ]);

        // Mini App order intake: the status message in the staff group.
        if ($this->intake !== null && preg_match('/^(intake_[a-z]+):(\d+)$/', $data, $im)) {
            $this->_handleIntake($callbackId, $im[1], (int) $im[2], $messageId, $username, $actorName);
            $response->getBody()->write('ok');
            return $response;
        }

        if (!preg_match('/^([a-z_]+):(\d+)$/', $data, $m) || !isset(self::ACTION_MAP[$m[1]])) {
            // Telegram leaves the button in a "loading" spinner forever if we
            // don't answer the callback. Always close the loop with a visible
            // message, even for unknown actions.
            $this->logger->warning('webhook.callback.unknown_data', ['data' => $data, 'user' => $username]);
            $this->bot->answerCallbackQuery(
                $callbackId,
                'Неизвестная кнопка: ' . ($data !== '' ? $data : '(пустые данные)'),
                true
            );
            $response->getBody()->write('ok');
            return $response;
        }

        $actionName = $m[1];
        $actionId   = (int) $m[2];
        $perms      = $this->_permissions($username);

        $allowed = match (true) {
            in_array($actionName, self::POSTER_ACTIONS, true) => $perms['canPoster'],
            in_array($actionName, self::IGNORE_ACTIONS, true) => $perms['canIgnore'],
            // Откат афиши — только из чата, куда бот шлёт отчёты об её обновлении;
            // в группе — только админ, а не любой участник.
            $actionName === 'afisha_undo' => $this->afishaUndoAllowed($chatId, $perms['isAdmin']),
            default                                            => false,
        };

        if (!$allowed) {
            $permLabel = self::ACTION_PERMISSION_LABEL[$actionName] ?? $actionName;
            $msg = $username !== ''
                ? "Нет доступа для @{$username}.\nНужно право «{$permLabel}» — попросите админа поставить галочку на /admin/access."
                : 'Нет доступа: у вашего Telegram нет публичного @username — добавьте его в настройках профиля Telegram, затем попросите админа выдать права на /admin/access.';
            $this->logger->warning('webhook.callback.denied', [
                'action'   => $actionName,
                'user'     => $username ?: '(no username)',
                'has_user' => $username !== '',
                'perms'    => $perms,
            ]);
            $this->bot->answerCallbackQuery($callbackId, $msg, true);
            $response->getBody()->write('ok');
            return $response;
        }

        // Bind the bot to the chat where the callback came from. Without
        // this, actions calling $ctx->bot->deleteMessage()/editMessageText()
        // hit Telegram with chat_id="" because the DI-built bot has no
        // default chat (TELEGRAM_CHAT_ID is only set in TelegramAlertService).
        // Symptom in logs: telegram.api_error 'Bad Request: chat identifier
        // is not specified'.
        $boundBot = $this->bot->withChatId($chatId);
        $ctx      = new ActionContext($this->db, $boundBot, $actionId, $chatId, $messageId, $callbackId, $username, $actorName);
        $result   = '';
        $errored  = false;
        try {
            /** @var ActionInterface $action */
            $action = new (self::ACTION_MAP[$actionName])();
            $result = $action->handle($ctx);
        } catch (\Throwable $e) {
            $errored = true;
            $this->logger->error('webhook.action_error', [
                'action' => $actionName,
                'id'     => $actionId,
                'err'    => $e->getMessage(),
                'file'   => $e->getFile(),
                'line'   => $e->getLine(),
            ]);
            // Show the actual exception text in the popup (truncated to
            // Telegram's 200-char limit) so the operator can copy it back.
            $result = 'Ошибка: ' . substr($e->getMessage(), 0, 180);
        }

        if ($result !== '') {
            // Errors: show as alert (modal popup that requires dismiss).
            // Successes: short toast that auto-dismisses.
            $this->bot->answerCallbackQuery($callbackId, $result, $errored);
        }
        // If the action returned '' it already called answerCallbackQuery
        // itself — we don't double-answer (Telegram returns 400 otherwise).

        $response->getBody()->write('ok');
        return $response;
    }

    /**
     * Сообщение из группы-афиши → обновить расписание на сайте.
     *
     * Разбор идёт через ИИ и занимает секунды, поэтому работаем ПОСЛЕ ответа
     * Telegram: иначе он решит, что вебхук завис, и начнёт слать повторы.
     */
    private function _maybeUpdateAfisha(array $msg): void
    {
        if (!AfishaUpdater::isCandidate($msg)) {
            return;
        }
        $updater = new AfishaUpdater(new AfishaStore(), AiBrokerClient::fromConfig(), $this->bot, $this->logger, new TelegramRoutes($this->db));
        $logger  = $this->logger;
        register_shutdown_function(static function () use ($updater, $msg, $logger): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            ignore_user_abort(true);
            set_time_limit(AfishaUpdater::AI_DEADLINE_SEC + 60);
            try {
                $updater->handle($msg);
            } catch (\Throwable $e) {
                $logger->error('afisha.crashed', ['err' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            }
        });
    }

    /**
     * Pause / resume Mini App orders from the group. Anyone with the
     * «Игнор + ✅ Принято» right (or admin) may press.
     */
    private function _handleIntake(string $callbackId, string $action, int $arg, int $messageId, string $username, string $actorName): void
    {
        if (!$this->_permissions($username)['canIgnore']) {
            $this->bot->answerCallbackQuery($callbackId, "Нет доступа для @{$username}.\nНужно право «Игнор + ✅ Принято» — попросите админа поставить галочку на /admin/access.", true);
            return;
        }
        $who = $username !== '' ? '@' . $username : $actorName;
        try {
            switch ($action) {
                case 'intake_off':
                    $this->intake->showPauseChoices($messageId);
                    $this->bot->answerCallbackQuery($callbackId, 'До какого времени не принимать?');
                    return;
                case 'intake_back':
                    $this->intake->restoreKeyboard($messageId);
                    $this->bot->answerCallbackQuery($callbackId);
                    return;
                case 'intake_for':
                case 'intake_at':
                    $until = $this->intake->untilFor($action, $arg);
                    if ($until === null) { $this->bot->answerCallbackQuery($callbackId, 'Не понял время', true); return; }
                    $this->intake->pause($until, $who);
                    $this->bot->answerCallbackQuery($callbackId, 'Приём остановлен до ' . $until->format('H:i'));
                    return;
                case 'intake_on':
                    $note = $this->intake->resume($who);
                    $this->bot->answerCallbackQuery($callbackId, $note !== '' ? $note : 'Приём включён', $note !== '');
                    return;
            }
            $this->bot->answerCallbackQuery($callbackId, 'Неизвестная кнопка', true);
        } catch (\Throwable $e) {
            $this->logger->error('webhook.intake.failed', ['action' => $action, 'err' => $e->getMessage()]);
            $this->bot->answerCallbackQuery($callbackId, 'Не получилось — попробуйте ещё раз', true);
        }
    }

    private function afishaUndoAllowed(string $chatId, bool $isAdmin): bool
    {
        if ($chatId === '') {
            return false;
        }
        $routes = new TelegramRoutes($this->db);
        $to = $routes->get('afisha')['chat'];
        if ($to === '' || $chatId !== $to) {
            return false;
        }

        return !str_starts_with($chatId, '-') || $isAdmin;
    }

    private function _permissions(string $username): array
    {
        $perms = ['canIgnore' => false, 'canPoster' => false, 'isAdmin' => false];
        if ($username === '') {
            return $perms;
        }

        $t   = $this->db->t('users');
        $row = $this->db->query("SELECT permissions_json FROM {$t} WHERE telegram_username = ? LIMIT 1", [$username])->fetch();
        $p   = is_array($row) ? (json_decode((string) ($row['permissions_json'] ?? '{}'), true) ?? []) : [];

        $isAdmin        = !empty($p['admin']);
        $perms['isAdmin']  = $isAdmin;
        $perms['canIgnore'] = $isAdmin || !empty($p['telegram_ack']) || !empty($p['exclude_toggle']);
        $perms['canPoster'] = $isAdmin || !empty($p['vposter_button']);

        return $perms;
    }
}
