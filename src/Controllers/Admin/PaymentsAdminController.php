<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\OnlineOrder\Contracts\PaymentAccountSourceInterface;
use App\OnlineOrder\Domain\PaymentAccount;
use App\Order\Infrastructure\Csrf;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/payments — the account guests pay into by QR (Telegram Mini App
 * /order and the /onlineorder checkout). Saved in system_meta, applied to
 * the next QR shown; orders already waiting keep the QR they were given.
 */
final class PaymentsAdminController
{
    public function __construct(private readonly PaymentAccountSourceInterface $accounts) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $userEmail = (string)$request->getAttribute('user_email', '');
        $flash = ['ok' => '', 'err' => ''];
        $form = null;

        if ($request->getMethod() === 'POST') {
            $body = (array)($request->getParsedBody() ?? []);
            $form = [
                'bin'  => (string)($body['bank_bin'] ?? ''),
                'acc'  => (string)($body['account_no'] ?? ''),
                'name' => (string)($body['account_name'] ?? ''),
            ];
            if (!Csrf::verify((string)($body['csrf_token'] ?? ''))) {
                $flash['err'] = 'Сессия устарела — обновите страницу и сохраните ещё раз.';
            } else {
                try {
                    $account = PaymentAccount::fromInput($form['bin'], $form['acc'], $form['name']);
                    $this->accounts->save($account, $userEmail);
                    $flash['ok'] = 'Счёт сохранён. Новые QR-коды уже ведут на него.';
                    $form = null;
                } catch (\InvalidArgumentException $e) {
                    $flash['err'] = $e->getMessage();
                } catch (\Throwable $e) {
                    error_log('[admin/payments] save failed: ' . $e->getMessage());
                    $flash['err'] = 'Не удалось сохранить в базу. Попробуйте ещё раз.';
                }
            }
        }

        $account = $this->accounts->current();
        $origin  = $this->accounts->origin();
        $change  = $this->accounts->lastChange();
        $banks   = PaymentAccount::BANKS;
        $csrf    = Csrf::token();
        $form  ??= ['bin' => $account->bankBin, 'acc' => $account->accountNo, 'name' => $account->accountName];

        ob_start();
        require __DIR__ . '/../../Views/admin/payments.php';
        $content = (string)ob_get_clean();

        $pageTitle   = 'Оплата QR';
        $currentPath = '/admin/payments';
        $flashOk     = $flash['ok'];
        $flashErr    = $flash['err'];
        ob_start();
        require __DIR__ . '/../../Views/layout.php';
        $response->getBody()->write((string)ob_get_clean());
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
