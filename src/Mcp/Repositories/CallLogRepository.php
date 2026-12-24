<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Infrastructure\Database;
use App\Mcp\Contracts\CallLogInterface;
use App\Mcp\Domain\Caller;

final class CallLogRepository implements CallLogInterface
{
    public function __construct(private readonly Database $db) {}

    public function record(Caller $caller, string $tool, array $arguments, bool $ok, int $durationMs): void
    {
        Schema::ensure($this->db);
        if (random_int(1, 200) === 1) {
            $this->db->query("DELETE FROM {$this->db->t('mcp_calls')} WHERE created_at < NOW() - INTERVAL 180 DAY");
        }
        // Аргументы — даты, номера и короткие слова: длинный текст сюда попал бы по ошибке.
        $arguments = array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, 100) : (is_scalar($v) ? $v : null), $arguments);
        $json = json_encode((object) $arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->db->query(
            "INSERT INTO {$this->db->t('mcp_calls')} (user_email, token_id, tool, arguments_json, ok, duration_ms) VALUES (?, ?, ?, ?, ?, ?)",
            [$caller->email, $caller->tokenId, $tool, mb_strcut((string) $json, 0, 60000), (int) $ok, $durationMs]
        );
    }
}
