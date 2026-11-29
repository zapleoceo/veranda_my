<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Delivery\Infrastructure\OrderAppConfig;
use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Infrastructure\HttpClient;
use App\Infrastructure\TelegramBotClient;
use App\OnlineOrder\Contracts\PaymentAccountSourceInterface;
use App\OnlineOrder\Domain\PaymentAccount;
use App\Order\Infrastructure\Csrf;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/payments — «Онлайн-заказы»: the account guests prepay into by QR
 * (Telegram Mini App /order and /onlineorder) and where staff hear about
 * paid orders. Both saved in system_meta.
 */
final class PaymentsAdminController
{
    public function __construct(
        private readonly PaymentAccountSourceInterface $accounts,
        private readonly StaffNotifySettings           $staff,
        private readonly OrderAppConfig                $config,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userEmail = (string)$request->getAttribute('user_email', '');
        $flash = ['ok' => '', 'err' => ''];
        $form = null;
        $staffForm = null;

        if ($request->getMethod() === 'POST') {
            $body = (array)($request->getParsedBody() ?? []);
            if (!Csrf::verify((string)($body['csrf_token'] ?? ''))) {
                $flash['err'] = 'Сессия устарела — обновите страницу и сохраните ещё раз.';
            } elseif (($body['form'] ?? '') === 'staff') {
                $staffForm = $this->saveStaff($body, $flash);
            } else {
                $form = $this->saveAccount($body, $userEmail, $flash);
            }
        }

        $account = $this->accounts->current();
        $origin  = $this->accounts->origin();
        $change  = $this->accounts->lastChange();
        $banks   = PaymentAccount::BANKS;
        $csrf    = Csrf::token();
        $form  ??= ['bin' => $account->bankBin, 'acc' => $account->accountNo, 'name' => $account->accountName];
        $staff = [
            'enabled' => $this->staff->enabled(),
            'chat'    => $this->staff->chatId(),
            'thread'  => $this->staff->threadId(),
            'title'   => $this->staff->chatTitle(),
            'input'   => $staffForm['input'] ?? self::targetText($this->staff->chatId(), $this->staff->threadId()),
        ];

        ob_start();
        require __DIR__ . '/../../Views/admin/payments.php';
        $content = (string)ob_get_clean();

        $pageTitle   = 'Онлайн-заказы';
        $currentPath = '/admin/payments';
        $flashOk     = $flash['ok'];
        $flashErr    = $flash['err'];
        ob_start();
        require __DIR__ . '/../../Views/layout.php';
        $response->getBody()->write((string)ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function saveAccount(array $body, string $userEmail, array &$flash): ?array
    {
        $form = [
            'bin'  => (string)($body['bank_bin'] ?? ''),
            'acc'  => (string)($body['account_no'] ?? ''),
            'name' => (string)($body['account_name'] ?? ''),
        ];
        try {
            $this->accounts->save(PaymentAccount::fromInput($form['bin'], $form['acc'], $form['name']), $userEmail);
            $flash['ok'] = 'Счёт сохранён. Новые QR-коды уже ведут на него.';
            return null;
        } catch (\InvalidArgumentException $e) {
            $flash['err'] = $e->getMessage();
        } catch (\Throwable $e) {
            error_log('[admin/payments] save failed: ' . $e->getMessage());
            $flash['err'] = 'Не удалось сохранить в базу. Попробуйте ещё раз.';
        }
        return $form;
    }

    /** Checks the bot can see the group, saves, optionally sends a test message. */
    private function saveStaff(array $body, array &$flash): ?array
    {
        $input = trim((string)($body['target'] ?? ''));
        $enabled = !empty($body['enabled']);
        $test = !empty($body['test']);

        if ($input === '') {
            $this->staff->save(false, '', null, '');
            $flash['ok'] = 'Уведомления персоналу выключены, группа не выбрана.';
            return null;
        }
        $t = StaffNotifySettings::parseTarget($input);
        if ($t === null) {
            $flash['err'] = 'Не понял ссылку. Вставьте ссылку на сообщение в нужной теме (https://t.me/c/…/…/…) или ID группы.';
            return ['input' => $input];
        }
        $bot = new TelegramBotClient($this->config->botToken(), new HttpClient(timeoutSeconds: 8), $t['chat']);
        $info = $this->chatInfo($t['chat']);
        if ($info === null) {
            $flash['err'] = 'Бот @' . $this->config->botUsername() . ' не видит эту группу. Добавьте его в группу и сохраните ещё раз.';
            return ['input' => $input];
        }
        try {
            $this->staff->save($enabled, $t['chat'], $t['thread'], $info);
        } catch (\Throwable $e) {
            error_log('[admin/payments] staff save failed: ' . $e->getMessage());
            $flash['err'] = 'Не удалось сохранить в базу. Попробуйте ещё раз.';
            return ['input' => $input];
        }
        $flash['ok'] = 'Сохранено: «' . $info . '»' . ($t['thread'] ? ', тема #' . $t['thread'] : '')
            . ($enabled ? '. Уведомления включены.' : '. Уведомления выключены.');
        if ($test) {
            $sent = $bot->sendMessage('🧪 Тест: сюда будут приходить оплаченные заказы из Telegram Mini App.', $t['thread']);
            $flash['ok'] .= $sent ? ' Тестовое сообщение отправлено.' : ' Тест не доставлен — проверьте права бота в группе.';
        }
        return null;
    }

    /** Group title if the bot is a member, else null. */
    private function chatInfo(string $chatId): ?string
    {
        $token = $this->config->botToken();
        if ($token === '') return null;
        try {
            $j = (new HttpClient(timeoutSeconds: 8))->getJson('https://api.telegram.org/bot' . $token . '/getChat', ['chat_id' => $chatId]);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($j) || empty($j['ok'])) return null;
        return (string)($j['result']['title'] ?? $chatId);
    }

    private static function targetText(string $chat, ?int $thread): string
    {
        if ($chat === '') return '';
        return $chat . ($thread !== null ? '/' . $thread : '');
    }
}
