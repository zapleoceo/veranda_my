<?php

declare(strict_types=1);

namespace App\ReceiptSupply;

use App\Infrastructure\Database;

final class ReceiptStore
{
    private readonly string $table;
    private bool $ready = false;

    public function __construct(private readonly Database $db)
    {
        $this->table = $db->t('telegram_receipt_supplies');
    }

    public function ensureSchema(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->query("CREATE TABLE IF NOT EXISTS {$this->table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            chat_id BIGINT NOT NULL,
            topic_id BIGINT NOT NULL,
            source_key VARCHAR(64) NOT NULL,
            message_id BIGINT NOT NULL,
            author_id BIGINT NOT NULL,
            message_time BIGINT NOT NULL,
            photos_json TEXT NOT NULL,
            payment_text VARCHAR(1000) NOT NULL DEFAULT '',
            revision BIGINT NOT NULL DEFAULT 0,
            state VARCHAR(24) NOT NULL DEFAULT 'queued',
            draft_json MEDIUMTEXT NULL,
            offer_id BIGINT NULL,
            actor_id BIGINT NULL,
            supply_id BIGINT NULL,
            attempts INT NOT NULL DEFAULT 0,
            ready_after DATETIME NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY receipt_source (chat_id, source_key),
            KEY receipt_queue (state, ready_after, id),
            KEY receipt_message (chat_id, topic_id, message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->ready = true;
    }

    public function enqueue(array $photo, string $fileId): void
    {
        $this->ensureSchema();
        $chat = (string) $photo['chat']['id'];
        $topic = (int) $photo['message_thread_id'];
        $message = (int) $photo['message_id'];
        $album = (string) ($photo['media_group_id'] ?? '');
        $key = preg_match('/\A[0-9]{1,36}\z/', $album) ? 'album:' . $album : 'message:' . $message;
        $caption = mb_substr(trim((string) ($photo['caption'] ?? '')), 0, 1000);
        $photos = json_encode([$message => $fileId], JSON_THROW_ON_ERROR);

        $this->db->transaction(function () use ($chat, $topic, $message, $key, $caption, $photos, $photo, $fileId): void {
            $this->db->query("INSERT INTO {$this->table}
                (chat_id, topic_id, source_key, message_id, author_id, message_time, photos_json, payment_text, ready_after)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 12 SECOND))
                ON DUPLICATE KEY UPDATE id = id",
                [$chat, $topic, $key, $message, (int) ($photo['from']['id'] ?? 0), (int) $photo['date'], $photos, $caption]
            );
            $row = $this->db->query("SELECT * FROM {$this->table} WHERE chat_id = ? AND source_key = ? FOR UPDATE", [$chat, $key])->fetch();
            if ($row['state'] !== 'queued') {
                return;
            }
            $files = json_decode($row['photos_json'], true, 512, JSON_THROW_ON_ERROR);
            if (isset($files[$message])) {
                return;
            }
            if (count($files) >= 6) {
                $draft = json_encode(['notice' => 'В альбоме больше шести фото. Пришлите один чек отдельным сообщением.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $this->db->query("UPDATE {$this->table} SET state = 'review_notice', draft_json = ? WHERE id = ?", [$draft, $row['id']]);
                return;
            }
            $files[$message] = $fileId;
            ksort($files, SORT_NUMERIC);
            $payment = trim($row['payment_text'] . ' ' . $caption);
            $this->db->query("UPDATE {$this->table}
                SET photos_json = ?, message_id = ?, payment_text = ?, revision = revision + 1,
                    ready_after = DATE_ADD(NOW(), INTERVAL 12 SECOND)
                WHERE id = ?", [json_encode($files, JSON_THROW_ON_ERROR), array_key_first($files), mb_substr($payment, 0, 1000), $row['id']]);
        });
    }

    public function payment(string $chat, int $topic, int $message, int $author, string $text): void
    {
        $this->ensureSchema();
        // An unthreaded follow-up is linked only when there is a single recent receipt by its author.
        if ($message === 0) {
            $rows = $this->db->query("SELECT message_id FROM {$this->table}
                WHERE chat_id = ? AND topic_id = ? AND author_id = ? AND message_time >= UNIX_TIMESTAMP() - 300
                  AND state IN ('queued','awaiting_payment') ORDER BY id DESC LIMIT 2", [$chat, $topic, $author])->fetchAll();
            if (count($rows) !== 1) {
                return;
            }
            $message = (int) $rows[0]['message_id'];
        }
        $text = mb_substr($text, 0, 1000);
        $this->db->query("UPDATE {$this->table}
            SET payment_text = ?, revision = revision + 1, state = 'queued', ready_after = NOW()
            WHERE chat_id = ? AND topic_id = ? AND author_id = ? AND state IN ('queued','awaiting_payment')
              AND (message_id = ? OR JSON_CONTAINS_PATH(photos_json, 'one', ?))
              AND payment_text <> ?", [$text, $chat, $topic, $author, $message, '$."' . $message . '"', $text]);
    }

    public function find(int $id): ?array
    {
        $this->ensureSchema();
        $row = $this->db->query("SELECT * FROM {$this->table} WHERE id = ?", [$id])->fetch();
        return is_array($row) ? $row : null;
    }

    public function decide(array $row, bool $yes, int $actor): bool
    {
        return $this->db->query("UPDATE {$this->table} SET state = ?, actor_id = ?, ready_after = NOW()
            WHERE id = ? AND state = 'pending' AND offer_id = ?
              AND updated_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
            [$yes ? 'approved' : 'declined', $actor, $row['id'], $row['offer_id']])->rowCount() === 1;
    }

    public function next(): ?array
    {
        $this->ensureSchema();
        $row = $this->db->query("SELECT * FROM {$this->table} WHERE
            (state IN ('queued','approved','writing','declined','created','duplicate','review_notice','payment_notice','approved_review')
             AND ready_after <= NOW())
            OR (state = 'pending' AND updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR))
            OR (state = 'offering' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
            ORDER BY CASE WHEN state = 'queued' THEN 1 ELSE 0 END, id LIMIT 1")->fetch();
        return is_array($row) ? $row : null;
    }

    public function transition(array $row, string $state, array $fields = []): bool
    {
        $values = ['state' => $state] + $fields;
        $sets = array_map(static fn(string $column): string => "{$column} = ?", array_keys($values));
        $params = array_merge(array_values($values), [$row['id'], $row['state'], $row['revision']]);
        return $this->db->query("UPDATE {$this->table} SET " . implode(', ', $sets) .
            ' WHERE id = ? AND state = ? AND revision = ?', $params)->rowCount() === 1;
    }

    public function retry(array $row): void
    {
        $this->db->query("UPDATE {$this->table}
            SET attempts = attempts + 1, ready_after = DATE_ADD(NOW(), INTERVAL 2 MINUTE)
            WHERE id = ? AND state = ? AND revision = ?", [$row['id'], $row['state'], $row['revision']]);
    }
}
