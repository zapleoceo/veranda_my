<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Infrastructure\Database;
use App\Mcp\Domain\ToolError;
use App\Payday3\Contracts\PosterApiProviderInterface;

/** Pure reads: never use the web hall controller (it synchronizes settings on read). */
final class ReservationLayoutReader
{
    private const MAX_HALL_ROWS = 100;
    private const MAX_TABLE_ROWS = 200;
    private const MAX_LABEL_CHARS = 80;
    private const MAX_LABEL_BYTES = 320;

    public function __construct(
        private readonly PosterApiProviderInterface $poster,
        private readonly Database $db,
        private readonly string $configuredSpot,
    ) {}

    public function halls(int $spotId): array
    {
        $this->checkSpot($spotId);
        return ['spot_id' => $spotId, 'halls' => array_values($this->hallMap($spotId))];
    }

    public function tables(int $spotId, int $hallId): array
    {
        $this->checkSpot($spotId);
        // Prove hall membership before asking Poster for tables or reading local settings.
        if ($hallId <= 0 || !isset($this->hallMap($spotId)[$hallId])) {
            throw new ToolError('Hall not found in the configured spot.');
        }
        $rows = $this->poster->client()->request('spots.getTableHallTables', [
            'spot_id' => $spotId, 'hall_id' => $hallId, 'without_deleted' => 1,
        ], 'GET');
        $rows = self::checkedRows($rows, self::MAX_TABLE_ROWS, 'Table');
        $identified = false;
        $visible = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $rowHall = self::id($row['hall_id'] ?? null);
            $id = self::id($row['table_id'] ?? null);
            $hasSpot = array_key_exists('spot_id', $row);
            $rowSpot = $hasSpot ? self::id($row['spot_id']) : null;
            // The hall was proven for this spot; some Poster table rows omit spot_id.
            if ($rowHall === null || $id === null || ($hasSpot && $rowSpot === null)) continue;
            $identified = true;
            if ($rowHall !== $hallId || ($hasSpot && $rowSpot !== $spotId) || self::deleted($row)) continue;
            $visible[] = [$id, $row];
        }
        if ($rows !== [] && !$identified) throw new ToolError('Table list is unavailable: no identifiable rows.');
        if ($visible === []) return ['spot_id' => $spotId, 'hall_id' => $hallId, 'tables' => []];

        $settings = [];
        $table = $this->db->t('reservation_table_settings');
        // One extra record detects overflow instead of silently returning partial settings.
        $limit = self::MAX_TABLE_ROWS + 1;
        $stored = $this->db->query(
            "SELECT poster_table_id, scheme_num, display_name, bookable
             FROM {$table} WHERE spot_id = ? AND hall_id = ? LIMIT {$limit}",
            [$spotId, $hallId],
        )->fetchAll();
        if (count($stored) > self::MAX_TABLE_ROWS) {
            throw new ToolError('Table settings exceed the safe limit (200 rows).');
        }
        foreach ($stored as $row) {
            $id = self::id($row['poster_table_id'] ?? null);
            if ($id !== null) $settings[$id] = $row;
        }

        $out = [];
        foreach ($visible as [$id, $row]) {
            $cfg = $settings[$id] ?? [];
            $display = self::text($cfg['display_name'] ?? null);
            $scheme = self::id($cfg['scheme_num'] ?? null);
            $title = self::text($row['table_title'] ?? null);
            $num = self::text($row['table_num'] ?? null);
            $label = $display !== '' ? $display : ($scheme !== null ? (string)$scheme
                : ($title !== '' ? $title : ($num !== '' ? $num : '#' . $id)));
            // Unknown settings stay unknown; this is not a free-table or booking check.
            $out[$id] = [
                'poster_table_id' => $id, 'label' => $label, 'scheme_num' => $scheme,
                'display_name' => $display, 'table_title' => $title, 'table_num' => $num,
                'bookable' => isset($cfg['bookable']) ? (int)$cfg['bookable'] : null,
            ];
        }
        return ['spot_id' => $spotId, 'hall_id' => $hallId, 'tables' => array_values($out)];
    }

    private function checkSpot(int $spotId): void
    {
        if ($spotId <= 0 || self::id($this->configuredSpot) !== $spotId) {
            throw new ToolError('Spot not available.');
        }
    }

    /** @return array<int,array{hall_id:int,hall_name:string}> */
    private function hallMap(int $spotId): array
    {
        $rows = $this->poster->client()->request('spots.getSpotTablesHalls', ['spot_id' => $spotId], 'GET');
        $rows = self::checkedRows($rows, self::MAX_HALL_ROWS, 'Hall');
        $out = [];
        $identified = false;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $rowSpot = self::id($row['spot_id'] ?? null);
            $id = self::id($row['hall_id'] ?? $row['id'] ?? null);
            if ($rowSpot === null || $id === null) continue;
            $identified = true;
            if ($rowSpot !== $spotId || self::deleted($row)) continue;
            $name = self::text($row['hall_name'] ?? $row['name'] ?? null);
            if ($name === '') throw new ToolError('Hall list is unavailable: a hall name is missing.');
            $out[$id] = ['hall_id' => $id, 'hall_name' => $name];
        }
        if ($rows !== [] && !$identified) throw new ToolError('Hall list is unavailable: no identifiable rows.');
        ksort($out);
        return $out;
    }

    /** Reject overflowing or unexpected responses; do not silently omit possible halls/tables. */
    private static function checkedRows(mixed $rows, int $limit, string $kind): array
    {
        if (!is_array($rows) || !array_is_list($rows)) throw new ToolError("{$kind} list is unavailable.");
        if (count($rows) > $limit) throw new ToolError("{$kind} list exceeds the safe limit ({$limit} rows).");
        return $rows;
    }

    private static function id(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    private static function deleted(array $row): bool
    {
        return in_array($row['delete'] ?? null, [1, '1', true], true)
            || in_array($row['deleted'] ?? null, [1, '1', true], true)
            || !empty($row['deleted_at']);
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) return '';
        $text = trim((string)$value);
        if (strlen($text) > self::MAX_LABEL_BYTES || !mb_check_encoding($text, 'UTF-8')
            || mb_strlen($text, 'UTF-8') > self::MAX_LABEL_CHARS) {
            throw new ToolError('Hall or table label is unavailable: invalid or longer than 80 characters.');
        }
        return $text;
    }
}
