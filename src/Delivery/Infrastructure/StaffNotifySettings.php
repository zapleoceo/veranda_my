<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

use App\Infrastructure\Database;

/**
 * Where Mini App orders are announced to staff — set in /admin/payments
 * («Онлайн-заказы»), stored in system_meta. Off until the owner turns it on;
 * no .env fallback, so nothing is posted to a chat nobody chose.
 */
final class StaffNotifySettings
{
    private const K_ON     = 'tma_staff_notify_enabled';
    private const K_CHAT   = 'tma_staff_chat_id';
    private const K_THREAD = 'tma_staff_thread_id';
    private const K_TITLE  = 'tma_staff_chat_title';

    private ?array $row = null;
    private ?Database $conn = null;

    /** @param Database|\Closure():Database $db */
    public function __construct(private readonly Database|\Closure $db) {}

    public function enabled(): bool    { return ($this->load()[self::K_ON] ?? '0') === '1' && $this->chatId() !== ''; }
    public function chatId(): string   { return (string)($this->load()[self::K_CHAT] ?? ''); }
    public function threadId(): ?int   { $t = (int)($this->load()[self::K_THREAD] ?? 0); return $t > 0 ? $t : null; }
    public function chatTitle(): string { return (string)($this->load()[self::K_TITLE] ?? ''); }

    public function save(bool $enabled, string $chatId, ?int $threadId, string $title): void
    {
        $values = [
            self::K_ON     => $enabled ? '1' : '0',
            self::K_CHAT   => $chatId,
            self::K_THREAD => $threadId !== null ? (string)$threadId : '',
            self::K_TITLE  => mb_substr($title, 0, 120),
        ];
        $db = $this->db();
        $db->transaction(function () use ($db, $values): void {
            foreach ($values as $k => $v) {
                $db->query(
                    "INSERT INTO {$db->t('system_meta')} (meta_key, meta_value) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
                    [$k, $v]
                );
            }
        });
        $this->row = $values;
    }

    /**
     * «https://t.me/c/3889942420/5279/5283» (a message in a forum topic),
     * «https://t.me/c/3889942420/5283», «-1003889942420» or «-1003889942420/5279».
     *
     * @return ?array{chat:string, thread:?int}
     */
    public static function parseTarget(string $input): ?array
    {
        $s = trim($input);
        if (preg_match('~t\.me/c/(\d{5,})(?:/(\d+))?(?:/(\d+))?~', $s, $m)) {
            // /c/<id>/<topic>/<message>: the topic is the middle number;
            // /c/<id>/<message>: no topic.
            $thread = isset($m[3]) && $m[3] !== '' ? (int)$m[2] : null;
            return ['chat' => '-100' . $m[1], 'thread' => $thread];
        }
        if (preg_match('~^(-\d{5,})(?:\s*[/:#]\s*(\d+))?$~', $s, $m)) {
            return ['chat' => $m[1], 'thread' => isset($m[2]) ? (int)$m[2] : null];
        }
        return null;
    }

    private function db(): Database
    {
        return $this->conn ??= ($this->db instanceof \Closure ? ($this->db)() : $this->db);
    }

    private function load(): array
    {
        if ($this->row !== null) return $this->row;
        try {
            $db = $this->db();
            $rows = $db->query(
                "SELECT meta_key, meta_value FROM {$db->t('system_meta')} WHERE meta_key IN (?, ?, ?, ?)",
                [self::K_ON, self::K_CHAT, self::K_THREAD, self::K_TITLE]
            )->fetchAll();
            $out = [];
            foreach ($rows as $r) $out[(string)$r['meta_key']] = trim((string)$r['meta_value']);
            return $this->row = $out;
        } catch (\Throwable) {
            return $this->row = [];
        }
    }
}
