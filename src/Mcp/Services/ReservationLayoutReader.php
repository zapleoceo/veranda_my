<?php

declare(strict_types=1);

namespace App\Mcp\Services;

use App\Infrastructure\Database;
use App\Mcp\Domain\ToolError;
use App\Payday3\Contracts\PosterApiProviderInterface;

/** Pure reads: never use the web hall controller (it synchronizes settings on read). */
final class ReservationLayoutReader
{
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
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new ToolError('Table list is unavailable.');
        }

        $settings = [];
        $table = $this->db->t('reservation_table_settings');
        foreach ($this->db->query(
            "SELECT poster_table_id, scheme_num, display_name, bookable
             FROM {$table} WHERE spot_id = ? AND hall_id = ?",
            [$spotId, $hallId],
        )->fetchAll() as $row) {
            $id = self::id($row['poster_table_id'] ?? null);
            if ($id !== null) $settings[$id] = $row;
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || self::id($row['hall_id'] ?? null) !== $hallId
                || (array_key_exists('spot_id', $row) && self::id($row['spot_id']) !== $spotId)
                || self::deleted($row)) continue;
            $id = self::id($row['table_id'] ?? null);
            if ($id === null) continue;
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
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new ToolError('Hall list is unavailable.');
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || self::id($row['spot_id'] ?? null) !== $spotId || self::deleted($row)) continue;
            $id = self::id($row['hall_id'] ?? $row['id'] ?? null);
            $name = self::text($row['hall_name'] ?? $row['name'] ?? null);
            if ($id === null || $name === '') continue;
            $out[$id] = ['hall_id' => $id, 'hall_name' => $name];
        }
        ksort($out);
        return $out;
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
        return is_string($value) || is_int($value) ? trim((string)$value) : '';
    }
}
