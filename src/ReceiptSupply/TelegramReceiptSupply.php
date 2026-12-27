<?php

declare(strict_types=1);

namespace App\ReceiptSupply;

use App\Infrastructure\AiBrokerClient;
use App\Infrastructure\Database;
use App\Infrastructure\TelegramBotClient;
use App\Infrastructure\TelegramRoutes;
use App\Infrastructure\TelegramUserDirectory;
use App\Payday3\Services\PosterApiProvider;
use App\Services\UserPermissionsService;
use Psr\Log\LoggerInterface;

final class TelegramReceiptSupply
{
    public const ROUTE = 'receipt_supply';
    public const PERMISSION = 'telegram_supply';
    private readonly ReceiptStore $store;
    private readonly TelegramRoutes $routes;
    private readonly AiBrokerClient $ai;
    private readonly PosterReceipt $poster;

    public function __construct(
        private readonly Database $db,
        private readonly TelegramBotClient $bot,
        private readonly LoggerInterface $logger,
    ) {
        $this->store = new ReceiptStore($db);
        $this->routes = new TelegramRoutes($db);
        $this->ai = AiBrokerClient::fromConfig();
        $this->poster = new PosterReceipt(new PosterApiProvider(\App\Infrastructure\Config::get('POSTER_API_TOKEN')), $this->ai);
    }

    public function receive(array $message, bool $edited = false): bool
    {
        if (!$this->isTarget($message)) {
            return false;
        }
        $timestamp = (int) ($message['date'] ?? 0);
        if ($timestamp < time() - 86400 || $timestamp > time() + 60) {
            return false;
        }
        $file = ReceiptInput::photo($message);
        if ($file !== '' && (int) ($message['message_id'] ?? 0) > 0) {
            if ($edited) {
                $caption = trim((string) ($message['caption'] ?? ''));
                if (ReceiptInput::payment($caption) !== '') {
                    $this->store->payment((string) $message['chat']['id'], (int) $message['message_thread_id'],
                        (int) $message['message_id'], (int) ($message['from']['id'] ?? 0), $caption);
                }
            } else {
                $this->store->enqueue($message, $file);
            }
            return true;
        }

        $text = trim((string) ($message['text'] ?? ''));
        $reply = $message['reply_to_message'] ?? [];
        $replyPhoto = is_array($reply) ? ReceiptInput::photo($reply) : '';
        // An explicit command replying to the author's photo also works in Telegram privacy mode.
        $command = preg_match('/\A\/supply(?:@VerandamyBot)?(?:\s|$)/i', $text) === 1;
        if ($command && $replyPhoto !== '' && (int) ($reply['from']['id'] ?? 0) === (int) ($message['from']['id'] ?? 0)
            && (int) ($reply['date'] ?? 0) >= time() - 86400 && (int) ($reply['message_id'] ?? 0) > 0) {
            $reply['chat'] = $message['chat'];
            $reply['message_thread_id'] = $message['message_thread_id'];
            $this->store->enqueue($reply, $replyPhoto);
        }
        if (ReceiptInput::payment($text) !== '') {
            $this->store->payment((string) $message['chat']['id'], (int) $message['message_thread_id'],
                (int) ($reply['message_id'] ?? 0), (int) ($message['from']['id'] ?? 0), $text);
            return true;
        }
        return $command;
    }

    public function callback(array $callback): bool
    {
        if (!preg_match('/\Asupply_(yes|no):([1-9][0-9]{0,17})\z/', (string) ($callback['data'] ?? ''), $parts)) {
            return false;
        }
        $callbackId = (string) ($callback['id'] ?? '');
        $message = $callback['message'] ?? [];
        if (!$this->isTarget($message)) {
            $this->bot->answerCallbackQuery($callbackId, 'Предложение недоступно.', true);
            return true;
        }
        $actor = $callback['from'] ?? [];
        if (!$this->allowed($actor)) {
            $this->bot->answerCallbackQuery($callbackId, 'Нужно право «Поставки (Telegram)» в админке.', true);
            return true;
        }
        $row = $this->store->find((int) $parts[2]);
        if ($row === null || (string) $row['chat_id'] !== (string) $message['chat']['id']
            || (int) $row['topic_id'] !== (int) $message['message_thread_id']
            || (int) $row['offer_id'] !== (int) ($message['message_id'] ?? 0)
            || !$this->store->decide($row, $parts[1] === 'yes', (int) $actor['id'])) {
            $this->bot->answerCallbackQuery($callbackId, 'Предложение уже обработано или истекло.', true);
            return true;
        }
        $this->bot->answerCallbackQuery($callbackId, $parts[1] === 'yes' ? 'Проверяю и вношу поставку.' : 'Поставка отклонена.');
        $this->bot->withChatId((string) $row['chat_id'])->editMessageReplyMarkup((int) $row['offer_id']);
        return true;
    }

    private function isTarget(array $message): bool
    {
        if (($message['chat']['type'] ?? '') !== 'supergroup' || (int) ($message['message_thread_id'] ?? 0) <= 0) {
            return false;
        }
        $target = $this->routes->target(self::ROUTE);
        return $target !== null && $target['thread'] !== null
            && (string) ($message['chat']['id'] ?? '') === $target['chat']
            && (int) $message['message_thread_id'] === $target['thread'];
    }

    private function allowed(array $actor): bool
    {
        $id = (int) ($actor['id'] ?? 0);
        if ($id <= 0 || !empty($actor['is_bot'])) {
            return false;
        }
        $linked = (new TelegramUserDirectory($this->db))->findByTelegramId($id);
        if ($linked !== null) {
            return (int) $linked['is_active'] === 1
                && UserPermissionsService::effective($linked['permissions_json'])[self::PERMISSION];
        }
        // Some existing admin records have a Telegram handle without a numeric ID.
        // A numeric binding, when present, always takes priority over the handle.
        $username = strtolower((string) ($actor['username'] ?? ''));
        if (!preg_match('/\A[a-z0-9_]{5,32}\z/', $username)) {
            return false;
        }
        $users = $this->db->t('users');
        $rows = $this->db->query("SELECT telegram_user_id, permissions_json FROM {$users}
            WHERE is_active = 1 AND LOWER(TRIM(LEADING '@' FROM telegram_username)) = ? LIMIT 2", [$username])->fetchAll();
        return count($rows) === 1 && (int) $rows[0]['telegram_user_id'] === 0
            && UserPermissionsService::effective($rows[0]['permissions_json'])[self::PERMISSION];
    }

    public function run(): void
    {
        $target = $this->routes->target(self::ROUTE);
        if ($target === null || $target['thread'] === null
            || (int) $this->db->query("SELECT GET_LOCK('veranda_tg_receipt_supply', 0)")->fetchColumn() !== 1) {
            return;
        }
        try {
            $deadline = time() + 45;
            for ($i = 0; $i < 8 && time() < $deadline; $i++) {
                $row = $this->store->next();
                if ($row === null) {
                    break;
                }
                try {
                    if ((string) $row['chat_id'] !== $target['chat'] || (int) $row['topic_id'] !== $target['thread']) {
                        $this->store->transition($row, 'route_changed');
                        continue;
                    }
                    $this->process($row);
                } catch (\Throwable $e) {
                    $this->logger->warning('receipt_supply.process_failed', [
                        'receipt_id' => (int) $row['id'], 'state' => $row['state'], 'type' => get_class($e),
                    ]);
                    if ((int) $row['attempts'] >= 3 && in_array($row['state'], ['queued','approved','writing'], true)) {
                        $message = $row['state'] === 'writing'
                            ? 'Результат записи неизвестен. Проверьте Poster по метке ' . self::marker($row) . '.'
                            : 'Не удалось проверить чек в Poster. Нужна ручная проверка.';
                        $this->notice($row, $message, $row['state'] === 'queued' ? 'review_notice' : 'approved_review');
                    } else {
                        $this->store->retry($row);
                    }
                }
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('veranda_tg_receipt_supply')");
        }
    }

    private function process(array $row): void
    {
        $bot = $this->bot->withChatId((string) $row['chat_id']);
        switch ($row['state']) {
            case 'queued':
                $this->prepare($row, $bot);
                break;
            case 'approved':
                if ($this->draft($row)['date'] !== self::today()) {
                    $this->notice($row, 'Наступил новый день. Проверьте дату поставки вручную.', 'approved_review');
                    break;
                }
                $match = $this->poster->duplicate($this->draft($row), self::marker($row));
                if ($match !== null) {
                    $this->recordMatch($row, $match);
                    break;
                }
                // Persist the fact that a POST may be sent before calling Poster.
                if (!$this->store->transition($row, 'writing', ['attempts' => 0])) {
                    break;
                }
                $row['state'] = 'writing';
                try {
                    $id = $this->poster->create($this->draft($row), self::marker($row), self::photoUrl($row));
                } catch (\Throwable $e) {
                    $this->store->retry($row);
                    $this->logger->warning('receipt_supply.write_needs_reconciliation', ['receipt_id' => (int) $row['id']]);
                    break;
                }
                $this->store->transition($row, 'writing', ['supply_id' => $id]);
                break;
            case 'writing':
                $draft = $this->draft($row);
                $id = (int) ($row['supply_id'] ?? 0);
                if ($id === 0) {
                    $match = $this->poster->duplicate($draft, self::marker($row));
                    if (empty($match['own'])) {
                        throw new \RuntimeException('Awaiting Poster reconciliation');
                    }
                    $id = $match['id'];
                }
                if ($this->poster->verified($id, $draft, self::marker($row))) {
                    $this->store->transition($row, 'created', ['supply_id' => $id]);
                } else {
                    $this->notice($row, 'Поставка №' . $id . ' сохранена. Проверьте строки или счёт в Poster.', 'approved_review', $id);
                }
                break;
            case 'created':
            case 'duplicate':
                $id = (int) $row['supply_id'];
                $reply = $row['state'] === 'created'
                    ? 'Поставка №' . $id . ' внесена · ' . self::money($this->draft($row)['total'])
                    : 'Эта поставка уже есть в Poster · №' . $id;
                $this->finish($row, $bot, $reply, $id);
                break;
            case 'review_notice':
            case 'approved_review':
            case 'payment_notice':
                $draft = $this->draft($row);
                $state = $row['state'] === 'payment_notice' ? 'awaiting_payment' : 'review';
                $this->finish($row, $bot, (string) $draft['notice'], (int) ($row['supply_id'] ?? 0), $state);
                break;
            case 'offering':
                $this->store->transition($row, 'review');
                break;
            case 'declined':
            case 'pending':
                $this->removeOffer($row, $bot);
                $this->store->transition($row, $row['state'] === 'pending' ? 'expired' : 'rejected');
                break;
        }
    }

    private function prepare(array $row, TelegramBotClient $bot): void
    {
        $receipt = $this->draft($row)['receipt'] ?? null;
        if (!is_array($receipt)) {
            $images = [];
            foreach (json_decode($row['photos_json'], true, 512, JSON_THROW_ON_ERROR) as $fileId) {
                $data = $bot->downloadImage($fileId, 3500000);
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
                if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                    $this->notice($row, 'Пришлите фото чека в JPEG, PNG или WebP.', 'review_notice');
                    return;
                }
                $images[] = 'data:' . $mime . ';base64,' . base64_encode($data);
            }
            $receipt = ReceiptInput::recognize($this->ai, $images);
        }
        if (in_array($receipt['kind'] ?? '', ['household','other'], true)) {
            $this->store->transition($row, 'ignored');
            return;
        }
        if (($receipt['kind'] ?? '') !== 'food') {
            $this->notice($row, 'Чек смешанный или часть строк плохо читается. Нужна ручная проверка.', 'review_notice', 0, $receipt);
            return;
        }
        $payment = ReceiptInput::payment($row['payment_text']);
        if ($payment === '' || $payment === 'conflict') {
            $this->notice($row, 'Укажите в ответе на фото один счёт: СС — счёт Стаса, РС — вьетнамский счёт.', 'payment_notice', 0, $receipt);
            return;
        }
        try {
            $draft = $this->poster->prepare($receipt, $payment, self::today());
        } catch (\DomainException $e) {
            $this->notice($row, $e->getMessage(), 'review_notice', 0, $receipt);
            return;
        }
        $match = $this->poster->duplicate($draft, self::marker($row));
        if ($match !== null) {
            $this->recordMatch($row, $match);
            return;
        }
        $state = ['draft_json' => json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'attempts' => 0];
        if (!$this->store->transition($row, 'offering', $state)) {
            return;
        }
        $row['state'] = 'offering';
        $text = self::html('Внести поставку?') . "\n" . self::html(
            $draft['date'] . ' · ' . $draft['supplier'] . ' · ' . $draft['storage'] . "\n"
            . 'Счёт: ' . $draft['account'] . ' · ' . self::money($draft['total'])
        );
        $text .= "\n\n" . implode("\n", array_map(static fn(array $line): string =>
            self::html($line['name'] . ' · ' . $line['num'] . ' ' . $line['unit'] . ' · ' . self::money($line['amount'])), $draft['lines']));
        if (mb_strlen($text) > 3700) {
            $text = self::html('Внести поставку · ' . count($draft['lines']) . ' строк · ' . self::money($draft['total'])
                . "\n" . $draft['supplier'] . ' · ' . $draft['storage'] . ' · ' . $draft['account'])
                . "\n" . '<a href="https://veranda.my/supplies/receipt/' . (int) $row['id'] . '">Посмотреть все строки</a>';
        }
        $id = $bot->sendMessageWithKeyboard($text, [[
            ['text' => 'Да', 'callback_data' => 'supply_yes:' . $row['id']],
            ['text' => 'Нет', 'callback_data' => 'supply_no:' . $row['id']],
        ]], (int) $row['topic_id'], (int) $row['message_id']);
        if ($id !== null) {
            $this->store->transition($row, 'pending', ['offer_id' => $id]);
        }
    }

    private function recordMatch(array $row, array $match): void
    {
        if ($match['certain'] && $row['state'] === 'queued') {
            $this->store->transition($row, 'already_present', ['supply_id' => $match['id']]);
        } elseif ($match['certain']) {
            $this->store->transition($row, 'duplicate', ['supply_id' => $match['id']]);
        } else {
            $this->notice($row, 'В Poster есть поставка с таким же составом и суммой. Сверьте №' . $match['id'] . '.', 'approved_review', $match['id']);
        }
    }

    private function notice(array $row, string $notice, string $state, int $supplyId = 0, ?array $receipt = null): void
    {
        $payload = $this->draft($row);
        $payload['notice'] = $notice;
        if ($receipt !== null) {
            $payload['receipt'] = $receipt;
        }
        $this->store->transition($row, $state, [
            'draft_json' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'supply_id' => $supplyId ?: null,
            'ready_after' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d H:i:s'),
        ]);
    }

    private function finish(array $row, TelegramBotClient $bot, string $text, int $supplyId = 0, string $state = 'reported'): void
    {
        $this->removeOffer($row, $bot);
        if (!$this->store->transition($row, $state)) {
            return;
        }
        $html = self::html($text);
        if ($supplyId > 0) {
            $html .= "\n" . '<a href="' . self::html(PosterReceipt::link($supplyId)) . '">Открыть поставку</a>';
        }
        $id = $bot->sendMessageWithKeyboard($html, [], (int) $row['topic_id'], (int) $row['message_id']);
        if ($id === null) {
            $this->logger->warning('receipt_supply.telegram_delivery_unknown', ['receipt_id' => (int) $row['id']]);
        }
    }

    private function removeOffer(array $row, TelegramBotClient $bot): void
    {
        $id = (int) ($row['offer_id'] ?? 0);
        if ($id > 0 && !$bot->deleteMessage($id)) {
            $bot->editMessageReplyMarkup($id);
        }
    }

    private function draft(array $row): array
    {
        return json_decode((string) ($row['draft_json'] ?? ''), true) ?? [];
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
    }

    private static function marker(array $row): string
    {
        return '[tg-supply:' . substr((string) $row['chat_id'], 4) . ':' . $row['message_id'] . ']';
    }

    private static function photoUrl(array $row): string
    {
        return 'https://t.me/c/' . substr((string) $row['chat_id'], 4) . '/' . $row['topic_id'] . '/' . $row['message_id'];
    }

    public static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ') . ' ₫';
    }
}
