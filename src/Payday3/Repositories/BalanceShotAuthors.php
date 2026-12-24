<?php

declare(strict_types=1);

namespace App\Payday3\Repositories;

use App\Infrastructure\Database;
use App\Payday3\Services\BalanceShotStore;

/** Private, exact-file attribution in the existing finance audit table. No public metadata files. */
final class BalanceShotAuthors
{
    private const ACTION = 'balance_shot_author';

    /** @param \Closure():Database $database Resolve lazily: archive and Telegram survive a DB outage. */
    public function __construct(private readonly \Closure $database) {}

    public static function safeName(mixed $value): ?string
    {
        if (!is_string($value) || str_contains($value, '@')) return null;
        $value = trim(preg_replace('/[\p{C}\p{Z}]+/u', ' ', $value) ?? '');
        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    public function record(string $name, mixed $displayName): void
    {
        $author = self::safeName($displayName);
        if ($author === null || !BalanceShotStore::isValidName($name)) return;
        (new AuditLogRepository(($this->database)()))->record('', self::ACTION,
            ['file' => $name, 'author' => $author], hash('sha256', $name));
    }

    /** @param list<string> $names @return array<string,string> Only existing, explicitly attributed images. */
    public function forFiles(array $names): array
    {
        if ($names === []) return [];
        $db = ($this->database)();
        $table = $db->t('payday_audit_log');
        $result = [];
        foreach (array_chunk($names, 250) as $chunk) {
            $files = array_fill_keys($chunk, true);
            $params = array_map(static fn(string $file) => hash('sha256', $file), $chunk);
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $db->query("SELECT payload_json FROM {$table} WHERE action = ? AND fingerprint IN ({$in}) ORDER BY id", [self::ACTION, ...$params]);
            while ($row = $rows->fetch()) {
                $data = json_decode((string)$row['payload_json'], true);
                $file = $data['file'] ?? null;
                $author = self::safeName($data['author'] ?? null);
                if (is_string($file) && isset($files[$file]) && $author !== null) $result[$file] ??= $author;
            }
        }
        return $result;
    }
}
