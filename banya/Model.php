<?php
namespace Banya;

use App\Classes\PosterAPI;

class Model {
    private $api;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    const BANYA_HALL_ID = 9;
    const HOOKAH_CATEGORY_ID = 47;
    const BANYA_TABLES_WITHOUT_DELETED = 1;
    private const BANYA_ADDITIONAL_TABLE_ID = 141;
    private const MAX_REPORT_PAGES = 20000;
    private const MCP_REPORT_BUDGET_NS = 30_000_000_000;
    // PosterAPI::send() sets CURLOPT_TIMEOUT to 15 seconds on every request.
    private const POSTER_REQUEST_BUDGET_NS = 15_000_000_000;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(string|PosterAPI $token, ?\Closure $clock = null) {
        $this->api = $token instanceof PosterAPI ? $token : ($token ? new PosterAPI($token) : null);
        $this->clock = $clock ?? static fn(): int => (int) hrtime(true);
    }

    public function getApi() {
        return $this->api;
    }

    public function loadProductMap(?int $deadline = null): array {
        $products = $this->reportRows('menu.getProducts', [], $deadline);
        $map = [];
        foreach ($products as $p) {
            if (!is_array($p)) continue;
            $pid = (int)($p['product_id'] ?? 0);
            if ($pid <= 0) continue;
            $map[$pid] = [
                'name' => (string)($p['product_name'] ?? ''),
                'category_id' => (int)($p['category_id'] ?? $p['menu_category_id'] ?? $p['main_category_id'] ?? 0),
                'menu_category_id' => (int)($p['menu_category_id'] ?? $p['category_id'] ?? $p['main_category_id'] ?? 0),
                'sub_category_id' => (int)($p['sub_category_id'] ?? $p['menu_category_id2'] ?? $p['category2_id'] ?? 0),
                'category_name' => (string)($p['category_name'] ?? $p['main_category_name'] ?? ''),
                'sub_category_name' => (string)($p['sub_category_name'] ?? $p['category2_name'] ?? ''),
            ];
        }
        return $map;
    }

    public function loadSpotIds(?int $deadline = null): array {
        $rows = $this->reportRows('access.getSpots', [], $deadline);
        $ids = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $sid = (int)($r['spot_id'] ?? $r['id'] ?? 0);
            if ($sid > 0) $ids[] = $sid;
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    public function loadTableHalls(int $spotId): array {
        if ($spotId <= 0) return [];
        $rows = $this->api->request('spots.getTableHallTables', [
            'spot_id' => $spotId,
            'without_deleted' => self::BANYA_TABLES_WITHOUT_DELETED,
        ], 'GET');
        if (!is_array($rows)) $rows = [];
        $map = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $tid = (int)($r['table_id'] ?? 0);
            $hid = (int)($r['hall_id'] ?? 0);
            if ($tid > 0 && $hid > 0) $map[$tid] = $hid;
        }
        return $map;
    }

    /** @return list<array{table_id:int, table_num:string, table_title:string}> */
    public function loadTablesForHall(
        int $spotId,
        int $hallId,
        int $withoutDeleted = self::BANYA_TABLES_WITHOUT_DELETED,
        ?int $deadline = null
    ): array {
        if ($spotId <= 0 || $hallId <= 0) return [];
        $rows = $this->reportRows('spots.getTableHallTables', [
            'spot_id' => $spotId,
            'hall_id' => $hallId,
            'without_deleted' => $withoutDeleted,
        ], $deadline);
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $tid = $deadline === null ? (int)($r['table_id'] ?? 0) : self::positiveId($r['table_id'] ?? null);
            if ($tid === null || $tid <= 0) continue;
            if ($deadline !== null && self::positiveId($r['hall_id'] ?? $r['table_hall_id'] ?? null) !== $hallId) continue;
            $out[] = [
                'table_id' => $tid,
                'table_num' => (string)($r['table_num'] ?? ''),
                'table_title' => (string)($r['table_title'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return list<array{table_id:int, table_num:string, table_title:string}> */
    public function banyaTables(): array {
        return array_values($this->banyaTablesById($this->reportDeadline()));
    }

    /** @return array{checks:int, sum_minor:int, hookah_minor:int, without_minor:int, fetched:int} */
    public function tablePeriodTotals(string $dateFrom, string $dateTo, int $tableId): array {
        $deadline = $this->reportDeadline();
        if (!isset($this->banyaTablesById($deadline)[$tableId])) {
            throw new \DomainException('Стол недоступен в списке столов Бани.');
        }
        return $this->reportTotals($dateFrom, $dateTo, $deadline, $tableId);
    }

    /** @return array<int,array{table_id:int, table_num:string, table_title:string}> */
    private function banyaTablesById(int $deadline): array {
        $tables = [];
        foreach ($this->loadSpotIds($deadline) ?: [1] as $spotId) {
            foreach ($this->loadTablesForHall($spotId, self::BANYA_HALL_ID, 0, $deadline) as $table) {
                $tables[$table['table_id']] ??= $table;
            }
        }
        $additional = self::BANYA_ADDITIONAL_TABLE_ID;
        $tables[$additional] ??= ['table_id' => $additional, 'table_num' => (string)$additional, 'table_title' => (string)$additional];
        $this->assertReportTime($deadline);
        return $tables;
    }

    /**
     * Итоги закрытых чеков столов бани (+ стол 141) и кальянов категории 47.
     * Для существующего ежемесячного cron сохраняется один запрос чеков.
     * MCP дочитывает страницы по next_tr, как ajax=load и load_day.
     *
     * @return array{checks:int, sum_minor:int, hookah_minor:int, without_minor:int, fetched:int}
     */
    public function periodTotals(string $dateFrom, string $dateTo, bool $paginate = false): array {
        return $this->reportTotals($dateFrom, $dateTo, $paginate ? $this->reportDeadline() : null);
    }

    /**
     * Чеки, из которых складываются итоги periodTotals: те же отбор и пагинация.
     * Только поля чека без данных гостя.
     *
     * @return list<array{transaction_id:int, receipt_number:string, closed_at:?string, spot_id:int,
     *     table_id:int, table_name:string, waiter:string, sum_minor:int, hookah_sum_minor:int}>
     */
    public function periodChecks(string $dateFrom, string $dateTo): array {
        $list = [];
        $this->reportTotals($dateFrom, $dateTo, $this->reportDeadline(), null, $list);
        usort($list, static fn (array $a, array $b): int =>
            [$a['closed_at'], $a['transaction_id']] <=> [$b['closed_at'], $b['transaction_id']]);
        return $list;
    }

    /** @return array{checks:int, sum_minor:int, hookah_minor:int, without_minor:int, fetched:int} */
    private function reportTotals(string $dateFrom, string $dateTo, ?int $deadline, ?int $onlyTableId = null, ?array &$list = null): array {
        $productCat = [];
        foreach ($this->loadProductMap($deadline) as $pid => $p) {
            $productCat[$pid] = (int)$p['menu_category_id'];
        }
        $hallByTable = [];
        if ($onlyTableId === null) {
            foreach ($this->loadSpotIds($deadline) ?: [1] as $sid) {
                $rows = $this->reportRows('spots.getTableHallTables', [
                    'spot_id' => (int)$sid,
                    'without_deleted' => 0,
                ], $deadline);
                foreach ($rows as $r) {
                    if (!is_array($r)) continue;
                    $tid = (int)($r['table_id'] ?? 0);
                    $hid = (int)($r['hall_id'] ?? $r['table_hall_id'] ?? 0);
                    if ($tid > 0 && $hid > 0) $hallByTable[$tid] = $hid;
                }
            }
        }

        $params = [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
            'include_products' => 'true',
            'status' => 2,
        ];
        if ($onlyTableId !== null) $params['table_id'] = $onlyTableId;

        $seen = [];
        $fetched = 0;
        $checks = 0;
        $sumMinor = 0;
        $hookahMinor = 0;
        foreach ($this->reportTransactions($params, $deadline) as $tx) {
            $fetched++;
            if (!is_array($tx)) continue;
            if ($onlyTableId !== null && self::positiveId($tx['table_id'] ?? null) !== $onlyTableId) {
                throw new \UnexpectedValueException('Unexpected table in Poster Banya report');
            }
            $txId = $deadline !== null ? self::transactionId($tx) : (int)($tx['transaction_id'] ?? 0);
            if ($txId <= 0 || isset($seen[$txId])) continue;
            $seen[$txId] = true;
            $tableId = (int)($tx['table_id'] ?? 0);
            if ($tableId <= 0) continue;
            if ($onlyTableId === null && (int)($hallByTable[$tableId] ?? 0) !== self::BANYA_HALL_ID
                && $tableId !== self::BANYA_ADDITIONAL_TABLE_ID) continue;

            $checkSum = (int)($tx['payed_sum'] ?? $tx['sum'] ?? 0);
            if ($checkSum <= 0) continue;

            $products = $tx['products'] ?? null;
            if ($deadline !== null && (!is_array($products) || !array_is_list($products))) {
                throw new \DomainException('Poster не вернул полный список товаров для отчёта Бани.');
            }
            $hookahInCheck = 0;
            foreach (is_array($products) ? $products : [] as $p) {
                if (!is_array($p)) {
                    if ($deadline !== null) {
                        throw new \DomainException('Poster вернул некорректную позицию в списке товаров для отчёта Бани.');
                    }
                    continue;
                }
                if (($productCat[(int)($p['product_id'] ?? 0)] ?? 0) !== self::HOOKAH_CATEGORY_ID) continue;
                $numRaw = $p['num'] ?? $p['count'] ?? 0;
                $num = is_numeric($numRaw) ? (float)$numRaw : 0;
                $line = isset($p['payed_sum']) ? (int)$p['payed_sum'] : (int)($p['product_sum'] ?? 0);
                if ($line <= 0) $line = (int)round(((int)($p['product_price'] ?? 0)) * $num);
                if ($line > 0) $hookahInCheck += $line;
            }

            if ($list !== null) {
                // Только время закрытия: время открытия за него не выдаём.
                $closedAt = (string)($tx['date_close_date'] ?? '');
                if ($closedAt === '' || str_starts_with($closedAt, '0000')) {
                    $closedAt = $this->fmtTs((int)($tx['date_close'] ?? 0)) ?: null;
                }
                $list[] = [
                    'transaction_id' => $txId,
                    'receipt_number' => (string)($tx['receipt_number'] ?? $txId),
                    'closed_at' => $closedAt,
                    'spot_id' => (int)($tx['spot_id'] ?? 0),
                    'table_id' => $tableId,
                    'table_name' => (string)($tx['table_name'] ?? $tableId),
                    'waiter' => (string)($tx['name'] ?? $tx['employee_name'] ?? ''),
                    'sum_minor' => $checkSum,
                    'hookah_sum_minor' => $hookahInCheck,
                ];
            }

            $checks++;
            $sumMinor += $checkSum;
            $hookahMinor += $hookahInCheck;
        }

        $this->assertReportTime($deadline);
        return [
            'checks' => $checks,
            'sum_minor' => $sumMinor,
            'hookah_minor' => $hookahMinor,
            'without_minor' => $sumMinor - $hookahMinor,
            'fetched' => $fetched,
        ];
    }

    private function reportRows(string $method, array $params, ?int $deadline): array {
        $this->assertReportTime($deadline, self::POSTER_REQUEST_BUDGET_NS);
        $rows = $this->api->request($method, $params, 'GET');
        $this->assertReportTime($deadline);
        if ($deadline !== null) {
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException('Invalid Poster Banya report response');
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \UnexpectedValueException('Invalid Poster Banya report row');
                }
            }
        }
        return is_array($rows) ? $rows : [];
    }

    private function reportTransactions(array $params, ?int $deadline): iterable {
        if ($deadline === null) {
            yield from $this->reportRows('dash.getTransactions', $params, null);
            return;
        }

        $seenCursors = [];
        for ($page = 0; $page < self::MAX_REPORT_PAGES; $page++) {
            $rows = $this->reportRows('dash.getTransactions', $params, $deadline);
            if ($rows === []) {
                return;
            }
            $cursor = self::transactionId($rows[array_key_last($rows)]);
            if (isset($seenCursors[$cursor])) {
                throw new \UnexpectedValueException('Repeated Poster Banya report cursor');
            }
            $seenCursors[$cursor] = true;
            $params['next_tr'] = $cursor;
            yield from $rows;
        }
        throw new \UnexpectedValueException('Poster Banya report pagination limit reached');
    }

    private function assertReportTime(?int $deadline, int $reserve = 0): void {
        if ($deadline !== null && $deadline - ($this->clock)() <= $reserve) {
            throw new \DomainException('Не хватило времени, чтобы получить полный отчёт Бани. Повторите запрос позже.');
        }
    }

    private function reportDeadline(): int {
        return ($this->clock)() + self::MCP_REPORT_BUDGET_NS;
    }

    private static function transactionId(mixed $row): int {
        $value = is_array($row) ? ($row['transaction_id'] ?? null) : null;
        return self::positiveId($value) ?? throw new \UnexpectedValueException('Invalid Poster Banya transaction ID');
    }

    private static function positiveId(mixed $value): ?int {
        $id = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        return $id === false ? null : $id;
    }

    public function parseDate(string $s): ?string {
        $t = trim($s);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) ? $t : null;
    }

    public function fmtVnd($minor): string {
        $vnd = (int)round(((float)$minor) / 100);
        return number_format($vnd, 0, '.', ' ');
    }

    public function fmtTs(?int $ms): string {
        if (!$ms || $ms <= 0) return '';
        $dt = new \DateTime('@' . (int)round($ms / 1000));
        $dt->setTimezone(new \DateTimeZone('Asia/Ho_Chi_Minh'));
        return $dt->format('Y-m-d H:i:s');
    }
}
