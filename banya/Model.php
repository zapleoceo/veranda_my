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

    public function loadTablesForHall(int $spotId, int $hallId): array {
        if ($spotId <= 0 || $hallId <= 0) return [];
        $rows = $this->api->request('spots.getTableHallTables', [
            'spot_id' => $spotId,
            'hall_id' => $hallId,
            'without_deleted' => self::BANYA_TABLES_WITHOUT_DELETED,
        ], 'GET');
        if (!is_array($rows)) $rows = [];
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $tid = (int)($r['table_id'] ?? 0);
            if ($tid <= 0) continue;
            $out[] = [
                'table_id' => $tid,
                'table_num' => (string)($r['table_num'] ?? ''),
                'table_title' => (string)($r['table_title'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Итоги закрытых чеков столов бани (+ стол 141) и кальянов категории 47.
     * Для существующего ежемесячного cron сохраняется один запрос чеков.
     * MCP дочитывает страницы по next_tr, как ajax=load и load_day.
     *
     * @return array{checks:int, sum_minor:int, hookah_minor:int, without_minor:int, fetched:int}
     */
    public function periodTotals(string $dateFrom, string $dateTo, bool $paginate = false): array {
        $deadline = $paginate ? ($this->clock)() + self::MCP_REPORT_BUDGET_NS : null;
        $productCat = [];
        foreach ($this->loadProductMap($deadline) as $pid => $p) {
            $productCat[$pid] = (int)$p['menu_category_id'];
        }
        $spotIds = $this->loadSpotIds($deadline) ?: [1];
        $hallByTable = [];
        foreach ($spotIds as $sid) {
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

        $params = [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
            'include_products' => 'true',
            'status' => 2,
        ];

        $seen = [];
        $fetched = 0;
        $checks = 0;
        $sumMinor = 0;
        $hookahMinor = 0;
        foreach ($this->reportTransactions($params, $deadline) as $tx) {
            $fetched++;
            if (!is_array($tx)) continue;
            $txId = $paginate ? self::transactionId($tx) : (int)($tx['transaction_id'] ?? 0);
            if ($txId <= 0 || isset($seen[$txId])) continue;
            $seen[$txId] = true;
            $tableId = (int)($tx['table_id'] ?? 0);
            if ($tableId <= 0) continue;
            if ((int)($hallByTable[$tableId] ?? 0) !== self::BANYA_HALL_ID && $tableId !== 141) continue;

            $checkSum = (int)($tx['payed_sum'] ?? $tx['sum'] ?? 0);
            if ($checkSum <= 0) continue;

            $hookahInCheck = 0;
            foreach (is_array($tx['products'] ?? null) ? $tx['products'] : [] as $p) {
                if (!is_array($p)) continue;
                if (($productCat[(int)($p['product_id'] ?? 0)] ?? 0) !== self::HOOKAH_CATEGORY_ID) continue;
                $numRaw = $p['num'] ?? $p['count'] ?? 0;
                $num = is_numeric($numRaw) ? (float)$numRaw : 0;
                $line = isset($p['payed_sum']) ? (int)$p['payed_sum'] : (int)($p['product_sum'] ?? 0);
                if ($line <= 0) $line = (int)round(((int)($p['product_price'] ?? 0)) * $num);
                if ($line > 0) $hookahInCheck += $line;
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

    private static function transactionId(mixed $row): int {
        $value = is_array($row) ? ($row['transaction_id'] ?? null) : null;
        $id = (is_int($value) || is_string($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($id === false) {
            throw new \UnexpectedValueException('Invalid Poster Banya transaction ID');
        }
        return $id;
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
