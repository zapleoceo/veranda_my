<?php

declare(strict_types=1);

namespace App\Delivery\Services;

use App\Delivery\Infrastructure\StaffNotifySettings;
use App\Infrastructure\Database;
use App\Infrastructure\HttpClient;
use App\Infrastructure\Logger;
use App\Infrastructure\TelegramBotClient;

/**
 * Whether the Mini App takes orders right now, and the status message that
 * always sits at the bottom of the staff group.
 *
 * Open = a Poster cash shift is open AND it is 10:00 or later AND nobody
 * paused intake. Staff pause it from the group (choosing until when — the
 * message shows a countdown) and resume it the same way. Every change posts
 * a new status message (the old one is deleted) saying who did it; between
 * changes the message is edited (timer, missed guests). While closed, guests
 * who open the Mini App are counted as missed.
 *
 * State lives in system_meta; the cron calls tick() every minute.
 */
class OrderIntake
{
    public const OPEN_HOUR = 10;
    private const P = 'tma_intake_';
    private const KEYS = ['off_until', 'off_by', 'msg_id', 'last_open', 'changed_by', 'changed_at', 'reason', 'missed', 'missed_ids', 'missed_last'];

    private ?array $row = null;

    /** @param Database|\Closure():Database $db */
    public function __construct(
        private readonly Database|\Closure    $db,
        private readonly PosterCashShift      $shift,
        private readonly StaffNotifySettings  $staff,
        private readonly string               $botToken,
        private readonly ?\Closure            $clock = null,
    ) {}

    // ── Status ───────────────────────────────────────────────────

    /**
     * @return array{open:bool, reason:string, until:?\DateTimeImmutable, shift:?bool, shift_since:?string}
     *   reason: open | paused | morning | shift_closed | unknown
     */
    public function status(?\DateTimeImmutable $now = null): array
    {
        $now ??= $this->now();
        $until = $this->offUntil();
        $shift = $this->shift->current();
        $base = ['shift' => $shift['open'] ?? null, 'shift_since' => $shift['since'] ?? null];
        if ($until !== null && $until > $now) return ['open' => false, 'reason' => 'paused', 'until' => $until] + $base;
        $ten = $now->setTime(self::OPEN_HOUR, 0);
        if ($now < $ten) return ['open' => false, 'reason' => 'morning', 'until' => $ten] + $base;
        if ($shift === null) return ['open' => false, 'reason' => 'unknown', 'until' => null] + $base;
        if (!$shift['open']) return ['open' => false, 'reason' => 'shift_closed', 'until' => null] + $base;
        return ['open' => true, 'reason' => 'open', 'until' => null] + $base;
    }

    public function isOpen(): bool { return $this->status()['open']; }

    /** What the Mini App shows. */
    public function frontend(): array
    {
        $s = $this->status();
        return ['open' => $s['open'], 'reason' => $s['reason'], 'until' => $s['until']?->format(DATE_ATOM)];
    }

    /** A guest opened the Mini App while orders are off: one count per guest per pause. */
    public function noteMissed(int $tgUserId): void
    {
        if ($tgUserId <= 0 || $this->isOpen()) return;
        $ids = json_decode((string)($this->load()['missed_ids'] ?? '[]'), true);
        $ids = is_array($ids) ? $ids : [];
        if (in_array($tgUserId, $ids, true)) return;
        $ids[] = $tgUserId;
        $this->save(['missed' => (string)count($ids), 'missed_ids' => json_encode(array_slice($ids, -1000))]);
    }

    // ── Staff actions (from the group buttons) ───────────────────

    /** Pause until a time; $who is the Telegram nick or name. */
    public function pause(\DateTimeImmutable $until, string $who): void
    {
        $this->save(['off_until' => $until->format(DATE_ATOM), 'off_by' => $who]);
        $this->announce($who, $this->now());
    }

    /** @return string '' or why it stays closed (shown to the person who pressed). */
    public function resume(string $who): string
    {
        $this->save(['off_until' => '', 'off_by' => '']);
        $s = $this->status();
        $this->announce($who, $this->now());
        return match ($s['reason']) {
            'shift_closed' => 'Пауза снята, но кассовая смена закрыта — откройте смену в Poster.',
            'morning'      => 'Пауза снята. Приём откроется в 10:00.',
            'unknown'      => 'Пауза снята. Poster сейчас не отвечает — проверю через 5 минут.',
            default        => '',
        };
    }

    /** «Until when» choices: [label, minutes] or [label, -HHMM] for a clock time. */
    public static function pauseChoices(\DateTimeImmutable $now): array
    {
        return [
            [['30 мин', 'intake_for:30'], ['1 час', 'intake_for:60'], ['2 часа', 'intake_for:120']],
            [['До 18:00', 'intake_at:1800'], ['До завтра 10:00', 'intake_at:1000']],
            [['↩️ Отмена', 'intake_back:0']],
        ];
    }

    /** intake_for:N / intake_at:HHMM → the moment orders come back. */
    public function untilFor(string $action, int $arg): ?\DateTimeImmutable
    {
        $now = $this->now();
        if ($action === 'intake_for' && $arg > 0 && $arg <= 24 * 60) return $now->modify("+{$arg} minutes");
        if ($action === 'intake_at') {
            $h = intdiv($arg, 100); $m = $arg % 100;
            if ($h > 23 || $m > 59) return null;
            $t = $now->setTime($h, $m);
            return $t <= $now ? $t->modify('+1 day') : $t;
        }
        return null;
    }

    // ── Cron ─────────────────────────────────────────────────────

    /** Every minute: a state change posts a new message; otherwise the message is refreshed. */
    public function tick(): void
    {
        $now = $this->now();
        $s = $this->status($now);
        $row = $this->load();
        $was = ($row['last_open'] ?? '') === '' ? null : $row['last_open'] === '1';
        // An expired pause is cleared so the message stops showing it.
        if ($s['reason'] !== 'paused' && ($row['off_until'] ?? '') !== '') $this->save(['off_until' => '', 'off_by' => '']);
        if ($was === null || $was !== $s['open']) {
            $this->announce('автоматически', $now);
            return;
        }
        $this->refresh($now);
    }

    // ── The status message ───────────────────────────────────────

    /** Delete the old status message and post a fresh one at the bottom. */
    public function announce(string $who, \DateTimeImmutable $now): void
    {
        $s = $this->status($now);
        $prevOpen = ($this->load()['last_open'] ?? '') === '1';
        $values = ['last_open' => $s['open'] ? '1' : '0', 'changed_by' => $who, 'changed_at' => $now->format(DATE_ATOM), 'reason' => $s['reason']];
        // A new pause starts a new «missed» count; opening keeps the last count for the message.
        if (!$s['open'] && $prevOpen) $values += ['missed' => '0', 'missed_ids' => '[]'];
        if ($s['open'] && !$prevOpen) $values += ['missed_last' => (string)($this->load()['missed'] ?? '0'), 'missed' => '0', 'missed_ids' => '[]'];
        $this->save($values);

        $bot = $this->bot();
        if ($bot === null) return;
        $old = (int)($this->load()['msg_id'] ?? 0);
        if ($old > 0) { try { $bot->tryDeleteMessage($old); } catch (\Throwable) {} }
        $id = null;
        try { $id = $bot->sendMessageWithKeyboard($this->text($now), $this->keyboard($s), $this->staff->threadId()); }
        catch (\Throwable $e) { $this->log('post failed', $e); }
        $this->save(['msg_id' => (string)($id ?? 0)]);
    }

    /** Edit the current message in place (timer, missed guests); post one if there is none. */
    public function refresh(\DateTimeImmutable $now): void
    {
        $bot = $this->bot();
        if ($bot === null) return;
        $id = (int)($this->load()['msg_id'] ?? 0);
        if ($id <= 0) { $this->announce((string)($this->load()['changed_by'] ?? 'автоматически'), $now); return; }
        try { $bot->tryEditMessageText($id, $this->text($now), $this->keyboard($this->status($now))); }
        catch (\Throwable) { /* unchanged text or a deleted message: next change posts anew */ }
    }

    /** Show the «until when» choices on the status message. */
    public function showPauseChoices(int $messageId): void
    {
        $bot = $this->bot();
        if ($bot === null) return;
        $kb = array_map(static fn(array $row) => array_map(static fn(array $b) => ['text' => $b[0], 'callback_data' => $b[1]], $row), self::pauseChoices($this->now()));
        try { $bot->editMessageReplyMarkup($messageId, $kb); } catch (\Throwable) {}
    }

    public function restoreKeyboard(int $messageId): void
    {
        $bot = $this->bot();
        if ($bot === null) return;
        try { $bot->editMessageReplyMarkup($messageId, $this->keyboard($this->status())); } catch (\Throwable) {}
    }

    public function text(\DateTimeImmutable $now): string
    {
        $s = $this->status($now);
        $r = $this->load();
        $hm = static fn(?\DateTimeImmutable $t) => $t?->format('H:i') ?? '';
        $who = trim((string)($r['changed_by'] ?? ''));
        $at = ($r['changed_at'] ?? '') !== '' ? (new \DateTimeImmutable((string)$r['changed_at']))->setTimezone($now->getTimezone())->format('H:i') : '';
        $whoLine = $who === '' ? '' : ($who === 'автоматически' ? "Изменено автоматически в {$at}" : "Изменил: {$who} в {$at}");
        $missed = (int)($r['missed'] ?? 0);

        if ($s['open']) {
            $since = $s['shift_since'] ? ' (смена с ' . substr((string)$s['shift_since'], 11, 5) . ')' : '';
            $last = (int)($r['missed_last'] ?? 0);
            return "🟢 <b>Онлайн-заказы: ПРИНИМАЕМ</b>\nКассовая смена открыта{$since}\n{$whoLine}"
                . ($last > 0 ? "\n\nЗа прошлую паузу упустили гостей: {$last}" : '');
        }
        $why = match ($s['reason']) {
            'paused'       => '⏳ Включится в ' . $hm($s['until']) . ' — через ' . self::left($now, $s['until']),
            'morning'      => '🌅 Приём открывается в 10:00' . ($s['shift'] ? '' : ' (если смена открыта)'),
            'shift_closed' => 'Кассовая смена закрыта. Включится сам, когда откроют смену (проверяю каждые 5 мин).',
            default        => 'Poster не отвечает — проверяю каждые 5 минут.',
        };
        return "🔴 <b>Онлайн-заказы: НЕ ПРИНИМАЕМ</b>\n{$why}\n{$whoLine}\n\n😔 Упустили гостей: <b>{$missed}</b>";
    }

    private function keyboard(array $s): array
    {
        if ($s['open']) return [[['text' => '⛔ Остановить приём', 'callback_data' => 'intake_off:0']]];
        if ($s['reason'] === 'paused') {
            return [[['text' => '🟢 Включить сейчас', 'callback_data' => 'intake_on:0'], ['text' => '⏳ Изменить время', 'callback_data' => 'intake_off:0']]];
        }
        return [[['text' => '⏸ Не включать до…', 'callback_data' => 'intake_off:0']]];
    }

    private static function left(\DateTimeImmutable $now, ?\DateTimeImmutable $until): string
    {
        $m = $until === null ? 0 : max(0, (int)ceil(($until->getTimestamp() - $now->getTimestamp()) / 60));
        return $m >= 60 ? intdiv($m, 60) . ' ч ' . ($m % 60) . ' мин' : $m . ' мин';
    }

    // ── Storage ──────────────────────────────────────────────────

    private function offUntil(): ?\DateTimeImmutable
    {
        $v = (string)($this->load()['off_until'] ?? '');
        if ($v === '') return null;
        try { return (new \DateTimeImmutable($v))->setTimezone($this->now()->getTimezone()); } catch (\Throwable) { return null; }
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh'));
    }

    private function bot(): ?TelegramBotClient
    {
        if (!$this->staff->enabled() || trim($this->botToken) === '') return null;
        return new TelegramBotClient($this->botToken, new HttpClient(timeoutSeconds: 8), $this->staff->chatId());
    }

    private function db(): Database { return $this->db instanceof \Closure ? ($this->db)() : $this->db; }

    protected function load(): array
    {
        if ($this->row !== null) return $this->row;
        $this->row = [];
        try {
            $db = $this->db();
            $keys = array_map(static fn($k) => self::P . $k, self::KEYS);
            $in = implode(',', array_fill(0, count($keys), '?'));
            foreach ($db->query("SELECT meta_key, meta_value FROM {$db->t('system_meta')} WHERE meta_key IN ($in)", $keys)->fetchAll() as $r) {
                $this->row[substr((string)$r['meta_key'], strlen(self::P))] = (string)$r['meta_value'];
            }
        } catch (\Throwable) {}
        return $this->row;
    }

    protected function save(array $values): void
    {
        $this->row = $values + $this->load();
        $db = $this->db();
        foreach ($values as $k => $v) {
            $db->query(
                "INSERT INTO {$db->t('system_meta')} (meta_key, meta_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                [self::P . $k, (string)$v]
            );
        }
    }

    private function log(string $m, \Throwable $e): void
    {
        try { Logger::get()->warning('[tma/intake] ' . $m, ['err' => $e->getMessage()]); } catch (\Throwable) {}
    }
}
