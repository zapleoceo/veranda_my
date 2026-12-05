<?php
namespace App\Models;

class EmployeesModel {
    private $db;
    private $posterToken;
    private $ratesTable;

    /**
     * Отработанные минуты из строки dash.getWaitersSales.
     *
     * ВАЖНО: middle_time сюда НЕ подставляется, хотя раньше подставлялся.
     * Poster отдаёт worked_time = null, пока смена не закрыта, и код падал
     * на middle_time, трактуя его как минуты. Но middle_time — это средняя
     * длительность обслуживания чека В СЕКУНДАХ, к отработанному времени
     * отношения не имеющая: на закрытом дне у одного и того же сотрудника
     * одновременно worked_time=806 (мин) и middle_time=1814.
     *
     * Из-за подстановки табель за текущий день показывал выдуманные часы —
     * проверено на живых данных 2026-07-30: middle_time=1294.76 превращался
     * в 21.58 отработанных часа. Числа выглядели правдоподобно и никакой
     * ошибки не возникало, поэтому баг жил незамеченным.
     *
     * Теперь незакрытая смена честно даёт 0 («часов ещё нет»), а не фантом.
     */
    public static function workedMinutesFromRow(array $row): int {
        $worked = $row['worked_time'] ?? ($row['workedTime'] ?? null);
        return is_numeric($worked) ? (int)round((float)$worked) : 0;
    }

    public function __construct($db, $posterToken) {
        $this->db = $db;
        $this->posterToken = $posterToken;
        $this->ratesTable = $db->t('employee_rates');
        $this->initDb();
    }

    private function initDb() {
        try {
            $this->db->query(
                "CREATE TABLE IF NOT EXISTS {$this->ratesTable} (
                    user_id INT NOT NULL,
                    rate BIGINT NOT NULL DEFAULT 0,
                    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    updated_by VARCHAR(255) NULL,
                    PRIMARY KEY (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        } catch (\Throwable $e) {
        }
    }

    private function parseDate(string $s): ?string {
        $t = trim($s);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) ? $t : null;
    }

    private function mkDays(string $from, string $to): array {
        $out = [];
        $t1 = strtotime($from . ' 00:00:00');
        $t2 = strtotime($to . ' 00:00:00');
        if ($t1 === false || $t2 === false) return $out;
        if ($t2 < $t1) return $out;
        for ($t = $t1; $t <= $t2; $t += 86400) {
            $out[] = date('Y-m-d', $t);
        }
        return $out;
    }

    public function saveRate() {

    employees_require_write();

    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        employees_json_exit(['ok' => false, 'error' => 'Bad request'], 400);
    }
    $userId = (int)($j['user_id'] ?? 0);
    $rate = (string)($j['rate'] ?? '');
    $rateDigits = preg_replace('/\D+/', '', $rate);
    $rateInt = (int)($rateDigits !== '' ? $rateDigits : '0');
    if ($userId <= 0) {
        employees_json_exit(['ok' => false, 'error' => 'Bad request'], 400);
    }
    try {
        $by = trim((string)($_SESSION['user_email'] ?? $_SESSION['user_name'] ?? ''));
        $this->db->query(
            "INSERT INTO {$this->ratesTable} (user_id, rate, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate), updated_by = VALUES(updated_by)",
            [$userId, $rateInt, ($by !== '' ? $by : null)]
        );
        employees_json_exit(['ok' => true, 'user_id' => $userId, 'rate' => $rateInt], 200);
    } catch (\Throwable $e) {
        error_log((string)$e);
        employees_json_exit(['ok' => false, 'error' => 'Internal error'], 500);
    }
    }

    public function load() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $dateFrom = $this->parseDate((string)($_GET['date_from'] ?? ''));
    $dateTo = $this->parseDate((string)($_GET['date_to'] ?? ''));
    if ($dateFrom === null || $dateTo === null || $dateFrom > $dateTo) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Некорректный период'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $emps = $api->request('access.getEmployees', [], 'GET');
        if (!is_array($emps)) $emps = [];
        $roleByUser = [];
        foreach ($emps as $e) {
            if (!is_array($e)) continue;
            $uid = (int)($e['user_id'] ?? 0);
            if ($uid <= 0) continue;
            $roleByUser[$uid] = (string)($e['role_name'] ?? '');
        }
        $rows = $api->request('dash.getWaitersSales', [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
        ], 'GET');
        if (!is_array($rows)) $rows = [];

        $out = [];
        $byUid = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $uid = (int)($r['user_id'] ?? 0);
            if ($uid <= 0) continue;
            $name = (string)($r['name'] ?? '');
            $clients = (int)($r['clients'] ?? 0);
            $workedMin = self::workedMinutesFromRow($r);
            $workedHours = $workedMin > 0 ? round($workedMin / 60, 2) : 0;
            $byUid[$uid] = [
                'user_id' => $uid,
                'name' => $name,
                'checks' => $clients,
                'worked_hours' => $workedHours,
            ];
        }

        $uids = [];
        foreach ($emps as $e) {
            if (!is_array($e)) continue;
            $uid = (int)($e['user_id'] ?? 0);
            if ($uid <= 0) continue;
            $uids[$uid] = true;
            $empName = trim((string)($e['name'] ?? ''));
            $role = trim((string)($e['role_name'] ?? ''));
            $w = $byUid[$uid] ?? null;
            $out[] = [
                'user_id' => $uid,
                'name' => ($empName !== '' ? $empName : (string)($w['name'] ?? '')),
                'role_name' => $role,
                'checks' => (int)($w['checks'] ?? 0),
                'worked_hours' => (float)($w['worked_hours'] ?? 0),
                'tips_card' => 0,
            ];
        }
        $rateByUser = [];
        $uidList = array_keys($uids);
        if ($uidList) {
            $place = implode(',', array_fill(0, count($uidList), '?'));
            $rateRows = $this->db->query(
                "SELECT user_id, rate FROM {$this->ratesTable} WHERE user_id IN ({$place})",
                $uidList
            )->fetchAll();
            foreach ($rateRows as $rr) {
                $u = (int)($rr['user_id'] ?? 0);
                if ($u <= 0) continue;
                $rateByUser[$u] = (int)($rr['rate'] ?? 0);
            }
        }
        foreach ($out as &$row) {
            $u = (int)($row['user_id'] ?? 0);
            $row['rate'] = (int)($rateByUser[$u] ?? 0);
        }
        unset($row);
        usort($out, fn($a, $b) => ($b['checks'] <=> $a['checks']));
        echo json_encode(['ok' => true, 'rows' => $out, 'tips_mode' => 'client'], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    /**
     * GET /employees/?ajax=tabel&date_from=YYYY-MM-DD&date_to=YYYY-MM-DD
     *
     * Builds the timesheet matrix: rows = employees (from
     * access.getEmployees), columns = days (from period), cell =
     * worked_time (hours) on that day for that user_id.
     *
     * Implementation: one dash.getWaitersSales call per day, fired in
     * parallel via curl_multi (same pattern as tipsRun). For a 14-day
     * period that's ~14 HTTP requests, all in flight at once.
     *
     * Response:
     *   { ok: true,
     *     days:    ["2026-05-01", "2026-05-02", ...],
     *     rows:    [{user_id, name, role, by_day: {iso: hours}, total}],
     *     totals:  {by_day: {iso: hours}, grand: hours} }
     */
    public function tabel() {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        @set_time_limit(120);

        $dateFrom = $this->parseDate((string)($_GET['date_from'] ?? ''));
        $dateTo   = $this->parseDate((string)($_GET['date_to']   ?? ''));
        if ($dateFrom === null || $dateTo === null || $dateFrom > $dateTo) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Некорректный период'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $days = $this->mkDays($dateFrom, $dateTo);
        if (!$days) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Нет дней'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $api  = new \App\Classes\PosterAPI($this->posterToken);
            $emps = $api->request('access.getEmployees', [], 'GET');
            if (!is_array($emps)) $emps = [];

            // Two parallel curl streams per day:
            //   • dash.getWaitersSales — `worked_time` (minutes) ⇒ hours.
            //     This is the authoritative source — covers everyone who
            //     clocks in (waiters, kitchen, managers).
            //   • dash.getTransactions  — first/last check timestamps
            //     used to APPROXIMATE shift start/end. Only meaningful
            //     for people who actually close checks (waitstaff/bar).
            //     For others (kitchen, managers) it'll come back empty
            //     and the cell will show hours without a time range.
            // No third endpoint exists in this Poster tier — exhaustive
            // probing confirmed access.* / dash.* / statistics.* /
            // staff.* / time.* / v3/staff/... all return Method Not
            // Allowed or 404.
            $token        = $this->posterToken;
            $salesBase    = 'https://joinposter.com/api/dash.getWaitersSales';
            $txBase       = 'https://joinposter.com/api/dash.getTransactions';
            $mh           = curl_multi_init();
            $salesMap     = []; // dayIdx => handle (dash.getWaitersSales)
            $txMap        = []; // dayIdx => handle (dash.getTransactions)
            $mkHandle = static function (string $url): \CurlHandle {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 20);
                return $ch;
            };
            foreach ($days as $i => $d) {
                $ymd = str_replace('-', '', $d);
                $salesUrl = $salesBase . '?token=' . urlencode($token) . '&dateFrom=' . $ymd . '&dateTo=' . $ymd;
                // No `status=2` filter — open + cancelled checks also have
                // a `date` (open time) we can use as a shift-start signal,
                // widening coverage for people who closed few checks that
                // day. We still skip the heavy children fields.
                $txUrl    = $txBase    . '?token=' . urlencode($token) . '&dateFrom=' . $ymd . '&dateTo=' . $ymd
                          . '&include_history=false&include_products=false&include_delivery=false';
                $salesMap[(int)$i] = $mkHandle($salesUrl);
                $txMap[(int)$i]    = $mkHandle($txUrl);
                curl_multi_add_handle($mh, $salesMap[$i]);
                curl_multi_add_handle($mh, $txMap[$i]);
            }
            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) curl_multi_select($mh, 0.2);
            } while ($active && $status == CURLM_OK);

            // hoursByUserDay[uid][iso] = hours
            // timeByUserDay[uid][iso]  = ['s' => 'HH:MM', 'e' => 'HH:MM']
            $hoursByUserDay = [];
            $timeByUserDay  = [];
            $readResp = static function (\CurlHandle $ch): array {
                $body = curl_multi_getcontent($ch);
                if (!is_string($body) || $body === '') return [];
                $data = json_decode($body, true);
                $resp = is_array($data) && isset($data['response']) ? $data['response'] : $data;
                return is_array($resp) ? $resp : [];
            };
            foreach ($salesMap as $i => $ch) {
                $iso = $days[$i];
                foreach ($readResp($ch) as $row) {
                    if (!is_array($row)) continue;
                    $uid = (int)($row['user_id'] ?? 0);
                    if ($uid <= 0) continue;
                    $workedMin = self::workedMinutesFromRow($row);
                    if ($workedMin <= 0) continue;
                    $h = round($workedMin / 60, 2);
                    $hoursByUserDay[$uid][$iso] = ($hoursByUserDay[$uid][$iso] ?? 0) + $h;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            // Normalise a Poster date field ("YYYY-MM-DD HH:MM:SS" or unix
            // ms) to "HH:MM" or null. Used for both `date` (open time)
            // and `date_close` (close time) per transaction so we widen
            // min/max coverage — any of the two beats nothing.
            $toHM = static function ($raw): ?string {
                $raw = (string) ($raw ?? '');
                if ($raw === '') return null;
                if (preg_match('/(\d{2}):(\d{2})(?::\d{2})?\s*$/', $raw, $m)) {
                    return $m[1] . ':' . $m[2];
                }
                if (is_numeric($raw) && (int)$raw > 0) {
                    $ts = (int)$raw;
                    if ($ts > 10000000000) $ts = (int)round($ts / 1000);
                    return date('H:i', $ts);
                }
                return null;
            };
            foreach ($txMap as $i => $ch) {
                $iso = $days[$i];
                foreach ($readResp($ch) as $tx) {
                    if (!is_array($tx)) continue;
                    $uid = (int)($tx['user_id'] ?? 0);
                    if ($uid <= 0) continue;
                    // Consider BOTH open and close timestamps — open
                    // pushes the min earlier (shift start), close pushes
                    // the max later (shift end). Either is enough on
                    // its own.
                    foreach ([$toHM($tx['date'] ?? ''), $toHM($tx['date_close'] ?? '')] as $hhmm) {
                        if ($hhmm === null) continue;
                        $cur = $timeByUserDay[$uid][$iso] ?? ['s' => $hhmm, 'e' => $hhmm];
                        if (strcmp($hhmm, $cur['s']) < 0) $cur['s'] = $hhmm;
                        if (strcmp($hhmm, $cur['e']) > 0) $cur['e'] = $hhmm;
                        $timeByUserDay[$uid][$iso] = $cur;
                    }
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);

            // Helper: HH:MM → minutes since 00:00. Used for the mismatch
            // flag below.
            $hmToMin = static function (string $hm): ?int {
                if (!preg_match('/^(\d{1,2}):(\d{2})$/', $hm, $m)) return null;
                return (int)$m[1] * 60 + (int)$m[2];
            };

            // Build rows. Include only employees with at least one shift in
            // the period — empty rows pollute the table.
            //
            // Mismatch flag: if (max_tx − min_tx) is more than 30 min
            // SHORTER than worked_time (from Poster's timesheet), set
            // `mismatch=true` on the cell. UI renders a small red dot
            // in the top-right corner. Indicates a likely under-reported
            // shift window (e.g. the employee clocked in but didn't
            // close checks for a big chunk of the shift) or a clock-in/
            // out gap.
            $MISMATCH_THRESHOLD_MIN = 30;
            $rows = [];
            $totalsByDay = array_fill_keys($days, 0.0);
            $grandTotal  = 0.0;
            foreach ($emps as $e) {
                if (!is_array($e)) continue;
                $uid = (int)($e['user_id'] ?? 0);
                if ($uid <= 0) continue;
                $byDayHours = $hoursByUserDay[$uid] ?? [];
                if (!$byDayHours) continue;
                $byDay = [];
                $total = 0.0;
                foreach ($byDayHours as $iso => $h) {
                    $total              += (float)$h;
                    $totalsByDay[$iso]  += (float)$h;
                    $s = $timeByUserDay[$uid][$iso]['s'] ?? '';
                    $e2 = $timeByUserDay[$uid][$iso]['e'] ?? '';
                    // Mismatch only when BOTH bounds exist; otherwise we
                    // have no tx-span to compare against (kitchen etc.).
                    $mismatch = false;
                    if ($s !== '' && $e2 !== '') {
                        $sm = $hmToMin($s);
                        $em = $hmToMin($e2);
                        if ($sm !== null && $em !== null && $em >= $sm) {
                            $txSpanMin     = $em - $sm;
                            $workedMin     = (int) round((float)$h * 60);
                            $diff          = $workedMin - $txSpanMin;
                            if ($diff > $MISMATCH_THRESHOLD_MIN) $mismatch = true;
                        }
                    }
                    $byDay[$iso] = [
                        'h' => round((float)$h, 2),
                        's' => $s,
                        'e' => $e2,
                        'm' => $mismatch,
                    ];
                }
                $grandTotal += $total;
                $rows[] = [
                    'user_id' => $uid,
                    'name'    => trim((string)($e['name'] ?? '')),
                    'role'    => trim((string)($e['role_name'] ?? '')),
                    'by_day'  => $byDay,
                    'total'   => round($total, 2),
                ];
            }
            usort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
            foreach ($totalsByDay as $k => $v) $totalsByDay[$k] = round((float)$v, 2);

            echo json_encode([
                'ok'     => true,
                'days'   => $days,
                'rows'   => $rows,
                'totals' => [
                    'by_day' => $totalsByDay,
                    'grand'  => round($grandTotal, 2),
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    public function hoursByDay() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $dateFrom = $this->parseDate((string)($_GET['date_from'] ?? ''));
    $dateTo = $this->parseDate((string)($_GET['date_to'] ?? ''));
    $userId = (int)($_GET['user_id'] ?? 0);
    if ($dateFrom === null || $dateTo === null || $dateFrom > $dateTo || $userId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cacheKey = 'hours_by_day_' . $userId . '_' . $dateFrom . '_' . $dateTo;
    $cached = $_SESSION[$cacheKey] ?? null;
    if (is_array($cached) && isset($cached['created_at']) && is_numeric($cached['created_at']) && (time() - (int)$cached['created_at']) < 3600) {
        echo json_encode(['ok' => true, 'user_id' => $userId, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'days' => $cached['days'] ?? [], 'total_hours' => $cached['total_hours'] ?? 0], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $days = $this->mkDays($dateFrom, $dateTo);
    if (!$days) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Нет дней'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $out = [];
        $total = 0.0;
        foreach ($days as $d) {
            $ymd = str_replace('-', '', $d);
            $rows = $api->request('dash.getWaitersSales', ['dateFrom' => $ymd, 'dateTo' => $ymd], 'GET');
            if (!is_array($rows)) $rows = [];
            $workedMin = 0;
            foreach ($rows as $r) {
                if (!is_array($r)) continue;
                $uid = (int)($r['user_id'] ?? 0);
                if ($uid !== $userId) continue;
                $workedMin = self::workedMinutesFromRow($r);
                break;
            }
            $h = $workedMin > 0 ? round($workedMin / 60, 2) : 0;
            $out[] = ['date' => $d, 'hours' => $h];
            $total += (float)$h;
        }
        $total = round($total, 2);
        $_SESSION[$cacheKey] = ['created_at' => time(), 'days' => $out, 'total_hours' => $total];
        echo json_encode(['ok' => true, 'user_id' => $userId, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'days' => $out, 'total_hours' => $total], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function tipsPrepare() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $dateFrom = $this->parseDate((string)($_GET['date_from'] ?? ''));
    $dateTo = $this->parseDate((string)($_GET['date_to'] ?? ''));
    if ($dateFrom === null || $dateTo === null || $dateFrom > $dateTo) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Некорректный период'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $days = $this->mkDays($dateFrom, $dateTo);
    if (!$days) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Нет дней'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $jobId = 'tips_' . uniqid('', true);
    $_SESSION[$jobId] = [
        'days' => $days,
        'index' => 0,
        'agg_user' => [],
        'agg_name' => [],
        'tips_mode' => null,
    ];
    echo json_encode(['ok' => true, 'job_id' => $jobId, 'total' => count($days)], JSON_UNESCAPED_UNICODE);
    exit;
    }

    public function tipsRun() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    @set_time_limit(120);
    $jobId = (string)($_GET['job_id'] ?? '');
    $batchSize = max(1, min(20, (int)($_GET['batch'] ?? 12)));
    if ($jobId === '' || !isset($_SESSION[$jobId])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad job'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $st = $_SESSION[$jobId];
    $days = (array)($st['days'] ?? []);
    $idx = (int)($st['index'] ?? 0);
    $aggUser = (array)($st['agg_user'] ?? []);
    $aggName = (array)($st['agg_name'] ?? []);
    $tipsMode = $st['tips_mode'] ?? null;
    if (!empty($st['canceled'])) {
        echo json_encode(['ok' => true, 'done' => $idx, 'total' => count($days), 'finished' => true, 'tips_mode' => ($tipsMode ?? 'none'), 'agg_user' => $aggUser, 'agg_name' => $aggName], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($idx >= count($days)) {
        echo json_encode(['ok' => true, 'done' => $idx, 'total' => count($days), 'finished' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $apiBase = 'https://joinposter.com/api/dash.getTransactions';
    $token = $this->posterToken;
    $chs = [];
    $map = [];
    $end = min(count($days), $idx + $batchSize);
    for ($i = $idx; $i < $end; $i++) {
        $d = str_replace('-', '', $days[$i]);
        $url = $apiBase . '?token=' . urlencode($token) . '&dateFrom=' . $d . '&dateTo=' . $d . '&status=2&include_history=false&include_products=false&include_delivery=false';
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        $chs[] = $ch;
        $map[(int)$i] = $ch;
    }
    $mh = curl_multi_init();
    foreach ($chs as $ch) curl_multi_add_handle($mh, $ch);
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) curl_multi_select($mh, 0.2);
    } while ($active && $status == CURLM_OK);
    foreach ($map as $i => $ch) {
        $body = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        if (!is_string($body) || $body === '') continue;
        $data = json_decode($body, true);
        $resp = is_array($data) && isset($data['response']) ? $data['response'] : $data;
        if (!is_array($resp)) continue;
        foreach ($resp as $tx) {
            if (!is_array($tx)) continue;
            if ($tipsMode === null) {
                $tipsMode = array_key_exists('tips_card', $tx) ? 'tips_card' : 'none';
            }
            $val = (int)($tx['tips_card'] ?? 0);
            if ($val <= 0) continue;
            $uidTx = (int)($tx['user_id'] ?? 0);
            $wName = trim((string)($tx['name'] ?? ''));
            if ($uidTx > 0) {
                if (!isset($aggUser[$uidTx])) $aggUser[$uidTx] = 0;
                $aggUser[$uidTx] += $val;
            } elseif ($wName !== '') {
                $k = mb_strtolower($wName, 'UTF-8');
                if (!isset($aggName[$k])) $aggName[$k] = 0;
                $aggName[$k] += $val;
            }
        }
    }
    curl_multi_close($mh);
    $idx = $end;
    $_SESSION[$jobId] = [
        'days' => $days,
        'index' => $idx,
        'agg_user' => $aggUser,
        'agg_name' => $aggName,
        'tips_mode' => $tipsMode,
    ];
    echo json_encode([
        'ok' => true,
        'done' => $idx,
        'total' => count($days),
        'finished' => ($idx >= count($days)),
        'tips_mode' => $tipsMode,
        'agg_user' => $aggUser,
        'agg_name' => $aggName,
        'job_id' => $jobId,
    ], JSON_UNESCAPED_UNICODE);
    exit;
    }

    public function tipsCancel() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $jobId = (string)($_GET['job_id'] ?? '');
    if ($jobId !== '' && isset($_SESSION[$jobId])) {
        $_SESSION[$jobId]['canceled'] = 1;
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['ok' => false], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function paySalary() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    employees_require_write();

    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $waiterId = (int)($j['waiter_id'] ?? 0);
    $salaryVnd = (int)($j['salary_vnd'] ?? 0);
    $empName = trim((string)($j['employee_name'] ?? ''));
    if ($empName !== '') {
        $empName = preg_replace('/\s+/u', ' ', $empName);
        $empName = preg_replace('/[^\p{L}\p{N}\s\.\-\'"()]+/u', '', (string)$empName);
        $empName = trim((string)$empName);
        if (mb_strlen($empName, 'UTF-8') > 60) $empName = mb_substr($empName, 0, 60, 'UTF-8');
    }
    if ($waiterId <= 0 || $salaryVnd <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $now = date('Y-m-d H:i:s');
        $by = trim((string)($_SESSION['user_email'] ?? $_SESSION['user_name'] ?? ''));
        $comment = 'SLR' . ($empName !== '' ? (' ' . $empName) : '') . ' ID=' . $waiterId . ($by !== '' ? (' by ' . $by) : '');
        $res = $api->request('finance.createTransactions', [
            'id' => (int)(time() * 1000 + random_int(0, 999)),
            'type' => 0,
            'category' => 6,
            'user_id' => 10,
            'amount_from' => $salaryVnd,
            'account_from' => 1,
            'date' => $now,
            'comment' => $comment,
        ], 'POST');
        echo json_encode(['ok' => true, 'created_id' => (int)$res, 'date' => $now, 'salary_vnd' => $salaryVnd, 'waiter_id' => $waiterId], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    /**
     * Resolve the existing Poster expense, never guess an ID or use Salary.
     * Finance categories are a flat list with parent_id links.
     * @return array{id:int,name:string}|null
     */
    public static function findPayExtraBonusCategory(array $categories): ?array {
        $payrollIds = [];
        foreach ($categories as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['category_id'] ?? 0);
            if ($id > 0 && strtolower(trim((string)($row['name'] ?? ''))) === 'payroll') {
                $payrollIds[$id] = true;
            }
        }

        $matches = [];
        foreach ($categories as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['category_id'] ?? 0);
            $parentId = (int)($row['parent_id'] ?? 0);
            $name = trim((string)($row['name'] ?? ''));
            if ($id <= 0 || $id === 4 || $id === 6 || !isset($payrollIds[$parentId])) continue;
            if (strtolower($name) !== 'bonus' || (((int)($row['operations'] ?? 0)) & 2) === 0) continue;
            if ((int)($row['delete'] ?? $row['deleted'] ?? 0) !== 0) continue;
            $matches[$id] = ['id' => $id, 'name' => $name];
        }
        return count($matches) === 1 ? reset($matches) : null;
    }

    public function payExtra() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    employees_require_write();

    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $waiterId = (int)($j['waiter_id'] ?? 0);
    $amountVnd = (int)($j['amount_vnd'] ?? 0);
    $kind = (string)($j['kind'] ?? '');
    $accountFrom = (int)($j['account_from'] ?? 0);
    $empName = trim((string)($j['employee_name'] ?? ''));
    if ($empName !== '') {
        $empName = preg_replace('/\s+/u', ' ', $empName);
        $empName = preg_replace('/[^\p{L}\p{N}\s\.\-\'"()]+/u', '', (string)$empName);
        $empName = trim((string)$empName);
        if (mb_strlen($empName, 'UTF-8') > 60) $empName = mb_substr($empName, 0, 60, 'UTF-8');
    }
    if ($waiterId <= 0 || $amountVnd <= 0 || $accountFrom <= 0 || !in_array($kind, ['tips', 'salary', 'bonus'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $now = date('Y-m-d H:i:s');
        $by = trim((string)($_SESSION['user_email'] ?? $_SESSION['user_name'] ?? ''));
        $prefix = match ($kind) {
            'salary' => 'SLR',
            'bonus' => 'BONUS',
            default => 'TIPS',
        };
        $comment = $prefix . ($empName !== '' ? (' ' . $empName) : '') . ' ID=' . $waiterId . ($by !== '' ? (' by ' . $by) : '');
        $categoryId = $kind === 'salary' ? 6 : 4;
        if ($kind === 'bonus') {
            try {
                $categories = $api->request('finance.getCategories', [], 'GET');
                $bonus = is_array($categories) ? self::findPayExtraBonusCategory($categories) : null;
            } catch (\Throwable $e) {
                employees_json_exit(['ok' => false, 'error' => 'Не удалось проверить категорию Payroll → Bonus в Poster. Выплата не проведена.'], 503);
            }
            if ($bonus === null) {
                employees_json_exit(['ok' => false, 'error' => 'В Poster не найдена однозначная статья расходов Payroll → Bonus. Выплата не проведена.'], 409);
            }
            $categoryId = $bonus['id'];
        }
        $res = $api->request('finance.createTransactions', [
            'id' => (int)(time() * 1000 + random_int(0, 999)),
            'type' => 0,
            'category' => $categoryId,
            'user_id' => 10,
            'amount_from' => $amountVnd,
            'account_from' => $accountFrom,
            'date' => $now,
            'comment' => $comment,
        ], 'POST');
        echo json_encode(['ok' => true, 'created_id' => (int)$res, 'date' => $now, 'amount_vnd' => $amountVnd, 'waiter_id' => $waiterId, 'kind' => $kind], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function ltpLoad() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    // Two-period model:
    //   • date_from / date_to  — work period (Tips/Salary calculation;
    //     kept for back-compat / response payload; not used for the
    //     finance.getTransactions query window).
    //   • paid_from / paid_to  — payment-search window (what THIS
    //     endpoint actually queries). Optional — when not supplied,
    //     fall back to work-period + 3 days (legacy behaviour).
    $dateFrom0 = $this->parseDate((string)($_GET['date_from'] ?? ''));
    $dateTo0   = $this->parseDate((string)($_GET['date_to']   ?? ''));
    if ($dateFrom0 === null || $dateTo0 === null || $dateFrom0 > $dateTo0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Некорректный период'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $paidFromIn = $this->parseDate((string)($_GET['paid_from'] ?? ''));
    $paidToIn   = $this->parseDate((string)($_GET['paid_to']   ?? ''));
    if ($paidFromIn !== null && $paidToIn !== null && $paidFromIn <= $paidToIn) {
        $dateFrom = $paidFromIn;
        $dateTo   = $paidToIn;
    } else {
        // Legacy fallback — search window = work + 3 days.
        $shift3   = static fn (string $d): ?string => (($ts = strtotime($d . ' +3 days')) === false) ? null : date('Y-m-d', $ts);
        $dateFrom = $shift3($dateFrom0);
        $dateTo   = $shift3($dateTo0);
    }
    if ($dateFrom === null || $dateTo === null || $dateFrom > $dateTo) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Некорректный период выплат'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $txs = $api->request('finance.getTransactions', [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
            'type' => 0,
        ], 'GET');
        if (!is_array($txs)) $txs = [];

        $strictPayerFilter = (string)($_ENV['LTP_STRICT_PAYER_USER_FILTER'] ?? '') === '1';
        $tipsAgg = [];
        $slrAgg = [];

        $pushAgg = function (array &$dst, int $id, int $ts, string $dateStr, int $amount, int $accountId): void {
            if (!isset($dst[$id])) $dst[$id] = ['total' => 0, 'items' => []];
            $dst[$id]['total'] = (int)$dst[$id]['total'] + $amount;
            $dst[$id]['items'][] = ['ts' => $ts, 'date' => $dateStr, 'amount' => $amount, 'account_id' => $accountId];
        };

        foreach ($txs as $t) {
            if (!is_array($t)) continue;
            $type = (string)($t['type'] ?? '');
            if ($type !== '0' && $type !== 'expense' && $type !== 'out') continue;

            $comment = trim((string)($t['comment'] ?? ''));
            if ($comment === '') continue;
            $isTips = stripos($comment, 'TIPS') === 0;
            $isSlr = stripos($comment, 'SLR') === 0;
            if (!$isTips && !$isSlr) continue;
            if (!preg_match('/\bID\s*=\s*(\d+)\b/i', $comment, $m)) continue;
            $empId = (int)$m[1];
            if ($empId <= 0) continue;

            if ($strictPayerFilter) {
                $uid = (int)($t['user_id'] ?? 0);
                if ($uid !== 10 && $uid !== 4) continue;
            } else {
                $cat = isset($t['category']) ? (int)$t['category'] : (isset($t['category_id']) ? (int)$t['category_id'] : 0);
                if ($cat > 0) {
                    if ($isTips && $cat !== 4) continue;
                    if ($isSlr && $cat !== 6) continue;
                }
                $acc = isset($t['account_from']) ? (int)$t['account_from'] : (isset($t['account_id']) ? (int)$t['account_id'] : 0);
                if ($acc > 0) {
                    if ($isTips && $acc !== 8) continue;
                    if ($isSlr && $acc !== 1 && $acc !== 2 && $acc !== 9) continue;
                }
            }

            $dt = $t['date'] ?? '';
            $ts = false;
            if (is_numeric($dt)) {
                $v = (int)$dt;
                if ($v > 10000000000) $v = (int)round($v / 1000);
                if ($v > 0) $ts = $v;
            } else {
                $s = trim((string)$dt);
                if ($s !== '') $ts = strtotime($s);
            }
            if ($ts === false || (int)$ts <= 0) continue;

            $amount = (int)($t['amount'] ?? 0);
            $acc = isset($t['account_from']) ? (int)$t['account_from'] : (isset($t['account_id']) ? (int)$t['account_id'] : 0);
            $dateStr = date('Y-m-d H:i:s', (int)$ts);
            if ($isTips) $pushAgg($tipsAgg, $empId, (int)$ts, $dateStr, $amount, $acc);
            else $pushAgg($slrAgg, $empId, (int)$ts, $dateStr, $amount, $acc);
        }

        $makeOut = function (array $agg): array {
            $out = [];
            foreach ($agg as $id => $v) {
                $items = (array)($v['items'] ?? []);
                usort($items, function ($a, $b) { return ((int)($b['ts'] ?? 0)) <=> ((int)($a['ts'] ?? 0)); });
                $payload = [];
                foreach ($items as $it) {
                    $d = (string)($it['date'] ?? '');
                    if ($d === '') continue;
                    $payload[] = ['date' => $d, 'amount' => (int)($it['amount'] ?? 0), 'account_id' => (int)($it['account_id'] ?? 0)];
                }
                $out[(string)$id] = ['total_amount' => (int)($v['total'] ?? 0), 'items' => $payload];
            }
            return $out;
        };

        echo json_encode(['ok' => true, 'tips' => $makeOut($tipsAgg), 'slr' => $makeOut($slrAgg), 'date_from' => $dateFrom, 'date_to' => $dateTo], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function fixSalaryTx() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $dateTo = date('Y-m-d');
    $tsFrom = strtotime($dateTo . ' -30 days');
    if ($tsFrom === false) $tsFrom = time() - 30 * 86400;
    $dateFrom = date('Y-m-d', $tsFrom);

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);

        $accById = [];
        try {
            $accs = $api->request('finance.getAccounts', [], 'GET');
            if (is_array($accs)) {
                foreach ($accs as $a) {
                    if (!is_array($a)) continue;
                    $aid = (int)($a['account_id'] ?? $a['id'] ?? 0);
                    if ($aid <= 0) continue;
                    $nm = trim((string)($a['name'] ?? $a['title'] ?? ''));
                    $accById[$aid] = $nm !== '' ? $nm : ('#' . $aid);
                }
            }
        } catch (\Throwable $e) {
        }

        $txs = $api->request('finance.getTransactions', [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
            'type' => 0,
        ], 'GET');
        if (!is_array($txs)) $txs = [];

        $rows = [];
        foreach ($txs as $t) {
            if (!is_array($t)) continue;
            $type = (string)($t['type'] ?? '');
            if ($type !== '0' && $type !== 'expense' && $type !== 'out') continue;

            $cat = isset($t['category']) ? (int)$t['category'] : (isset($t['category_id']) ? (int)$t['category_id'] : 0);
            if ($cat !== 6) continue;

            $dt = $t['date'] ?? '';
            $ts = false;
            if (is_numeric($dt)) {
                $v = (int)$dt;
                if ($v > 10000000000) $v = (int)round($v / 1000);
                if ($v > 0) $ts = $v;
            } else {
                $s = trim((string)$dt);
                if ($s !== '') $ts = strtotime($s);
            }
            if ($ts === false || (int)$ts <= 0) continue;

            $amountMinor = (int)($t['amount'] ?? 0);
            $amountVnd = (int)round($amountMinor / 100);
            $accId = isset($t['account_from']) ? (int)$t['account_from'] : (isset($t['account_id']) ? (int)$t['account_id'] : 0);
            $accName = $accId > 0 ? (string)($accById[$accId] ?? ('#' . $accId)) : '—';
            $comment = trim((string)($t['comment'] ?? ''));
            $txId = (int)($t['transaction_id'] ?? $t['id'] ?? 0);
            if ($txId <= 0) continue;

            $rows[] = [
                'ts' => (int)$ts,
                'transaction_id' => $txId,
                'date' => date('Y-m-d H:i', (int)$ts),
                'amount_vnd' => $amountVnd,
                'account_from' => $accName,
                'comment' => $comment,
            ];
        }

        usort($rows, fn($a, $b) => ((int)($b['ts'] ?? 0)) <=> ((int)($a['ts'] ?? 0)));
        foreach ($rows as &$r) { unset($r['ts']); }
        unset($r);

        echo json_encode(['ok' => true, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function fixSalaryUpdateComment() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    employees_require_write();

    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $transactionId = (int)($j['transaction_id'] ?? 0);
    $waiterId = (int)($j['waiter_id'] ?? 0);
    $empName = trim((string)($j['employee_name'] ?? ''));
    if ($empName !== '') {
        $empName = preg_replace('/\s+/u', ' ', $empName);
        $empName = preg_replace('/[^\p{L}\p{N}\s\.\-\'"()]+/u', '', (string)$empName);
        $empName = trim((string)$empName);
        if (mb_strlen($empName, 'UTF-8') > 60) $empName = mb_substr($empName, 0, 60, 'UTF-8');
    }
    if ($transactionId <= 0 || $waiterId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        // timezone=client задан явно, хотя сегодня это no-op.
        //
        // Ниже дата этой транзакции читается и записывается обратно через
        // finance.updateTransactions как date('dmY', strtotime($tx['date'])),
        // то есть трактуется в таймзоне PHP (Нячанг). Списочный метод
        // finance.getTransactions по умолчанию отдаёт КИЕВСКОЕ время (+03:00) и
        // требует timezone=client — проверено на транзакции 9520: 23:55 против
        // 19:55 для одного и того же момента. Поштучный метод сейчас отдаёт
        // время спота независимо от параметра (тоже проверено), но это
        // недокументированное умолчание: поменяется — и дата проводки для
        // операций после полуночи по Нячангу уедет на сутки назад, молча.
        // Явный параметр убирает эту зависимость.
        $tx = $api->request(
            'finance.getTransaction',
            ['transaction_id' => $transactionId, 'timezone' => 'client'],
            'GET'
        );
        if (!is_array($tx)) throw new \Exception('Transaction not found');

        $type = (string)($tx['type'] ?? '');
        $cat = (int)($tx['category_id'] ?? $tx['category'] ?? 0);
        if ($type !== '0' && $type !== 'expense' && $type !== 'out') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Unsupported transaction type'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($cat !== 6) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Not salary category'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $by = trim((string)($_SESSION['user_email'] ?? $_SESSION['user_name'] ?? ''));
        $prefix = 'SLR' . ($empName !== '' ? (' ' . $empName) : '') . ' ID=' . $waiterId . ($by !== '' ? (' by ' . $by) : '');

        $old = (string)($tx['comment'] ?? '');
        $rest = $old;
        if (preg_match('/^SLR\b/iu', $old)) {
            $rest = (string)preg_replace('/^SLR.*?ID=\d+(?:\s+by[^\n]*)?\s*/iu', '', $old, 1);
        }
        $rest = trim($rest);
        $newComment = $prefix . ($rest !== '' ? (' ' . $rest) : '');

        $bindingType = (int)($tx['binding_type'] ?? 0);
        $bindingId = (int)($tx['binding_id'] ?? 0);
        $amountMinor = (int)($tx['amount'] ?? 0);
        $amountVnd = (int)round(abs($amountMinor) / 100);

        if ($bindingType === 14 && $bindingId > 0) {
            $cs = $api->request('finance.getCashShiftTransaction', ['cash_shift_transaction_id' => $bindingId], 'GET');
            if (!is_array($cs)) throw new \Exception('Cash shift transaction not found');

            $payload = [
                'cash_shift_transaction_id' => $bindingId,
                'type_id' => (int)($cs['type'] ?? 3),
                'category_id' => 6,
                'user_id' => (int)($cs['user_id'] ?? $tx['user_id'] ?? 0),
                'amount' => $amountVnd,
                'is_fiscal' => (int)($cs['is_fiscal'] ?? 0),
                'comment' => $newComment,
            ];
            $api->request('finance.updateCashShiftTransaction', $payload, 'POST');
        } else {
            $dateRaw = (string)($tx['date'] ?? '');
            $tsDate = $dateRaw !== '' ? strtotime($dateRaw) : false;
            $dateDmy = $tsDate !== false ? date('dmY', $tsDate) : date('dmY');

            $payload = [
                'transaction_id' => $transactionId,
                'type' => 0,
                'category' => 6,
                'user_id' => (int)($tx['user_id'] ?? 0),
                'amount_from' => $amountVnd,
                'account_from' => (int)($tx['account_id'] ?? 0),
                'date' => $dateDmy,
                'comment' => $newComment,
            ];
            if (!empty($tx['agreement_date'])) {
                $payload['agreement_date'] = (string)$tx['agreement_date'];
            }
            $api->request('finance.updateTransactions', $payload, 'POST');
        }

        echo json_encode(['ok' => true, 'transaction_id' => $transactionId, 'comment' => $newComment], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function payMeta() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $categoryName = '';
        $accountName = '';
        $payerName = '';

        try {
            $cats = $api->request('finance.getCategories', [], 'GET');
            if (is_array($cats)) {
                foreach ($cats as $c) {
                    if (!is_array($c)) continue;
                    if ((int)($c['category_id'] ?? 0) === 4) {
                        $categoryName = trim((string)($c['name'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $accs = $api->request('finance.getAccounts', [], 'GET');
            if (is_array($accs)) {
                foreach ($accs as $a) {
                    if (!is_array($a)) continue;
                    if ((int)($a['account_id'] ?? $a['id'] ?? 0) === 8) {
                        $accountName = trim((string)($a['name'] ?? $a['title'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $emps = $api->request('access.getEmployees', [], 'GET');
            if (is_array($emps)) {
                foreach ($emps as $e) {
                    if (!is_array($e)) continue;
                    if ((int)($e['user_id'] ?? 0) === 10) {
                        $payerName = trim((string)($e['name'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        echo json_encode([
            'ok' => true,
            'category' => ['id' => 4, 'name' => $categoryName],
            'account_from' => ['id' => 8, 'name' => $accountName],
            'payer' => ['id' => 10, 'name' => $payerName],
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function payMetaSalary() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $categoryName = '';
        $accountName = '';
        $payerName = '';

        try {
            $cats = $api->request('finance.getCategories', [], 'GET');
            if (is_array($cats)) {
                foreach ($cats as $c) {
                    if (!is_array($c)) continue;
                    if ((int)($c['category_id'] ?? 0) === 6) {
                        $categoryName = trim((string)($c['name'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $accs = $api->request('finance.getAccounts', [], 'GET');
            if (is_array($accs)) {
                foreach ($accs as $a) {
                    if (!is_array($a)) continue;
                    if ((int)($a['account_id'] ?? $a['id'] ?? 0) === 1) {
                        $accountName = trim((string)($a['name'] ?? $a['title'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $emps = $api->request('access.getEmployees', [], 'GET');
            if (is_array($emps)) {
                foreach ($emps as $e) {
                    if (!is_array($e)) continue;
                    if ((int)($e['user_id'] ?? 0) === 10) {
                        $payerName = trim((string)($e['name'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        echo json_encode([
            'ok' => true,
            'category' => ['id' => 6, 'name' => $categoryName],
            'account_from' => ['id' => 1, 'name' => $accountName],
            'payer' => ['id' => 10, 'name' => $payerName],
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function payMetaExtra() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $accounts = [];
        try {
            $accs = $api->request('finance.getAccounts', [], 'GET');
            if (is_array($accs)) {
                foreach ($accs as $a) {
                    if (!is_array($a)) continue;
                    $id = (int)($a['account_id'] ?? $a['id'] ?? 0);
                    if ($id <= 0) continue;
                    $name = trim((string)($a['name'] ?? $a['title'] ?? ''));
                    $accounts[] = ['id' => $id, 'name' => $name];
                }
            }
        } catch (\Throwable $e) {
        }

        $payerName = '';
        try {
            $emps = $api->request('access.getEmployees', [], 'GET');
            if (is_array($emps)) {
                foreach ($emps as $e) {
                    if (!is_array($e)) continue;
                    if ((int)($e['user_id'] ?? 0) === 10) {
                        $payerName = trim((string)($e['name'] ?? ''));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        $catTipsName = '';
        $catSalaryName = '';
        $catBonus = null;
        try {
            $cats = $api->request('finance.getCategories', [], 'GET');
            if (is_array($cats)) {
                $catBonus = self::findPayExtraBonusCategory($cats);
                foreach ($cats as $c) {
                    if (!is_array($c)) continue;
                    $cid = (int)($c['category_id'] ?? 0);
                    if ($cid === 4) $catTipsName = trim((string)($c['name'] ?? ''));
                    if ($cid === 6) $catSalaryName = trim((string)($c['name'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
        }

        echo json_encode([
            'ok' => true,
            'categories' => [
                'tips' => ['id' => 4, 'name' => $catTipsName],
                'salary' => ['id' => 6, 'name' => $catSalaryName],
                'bonus' => $catBonus,
            ],
            'payer' => ['id' => 10, 'name' => $payerName],
            'accounts' => $accounts,
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function tipsBalance() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $accs = $api->request('finance.getAccounts', [], 'GET');
        if (!is_array($accs)) $accs = [];
        $accountId = 0;
        $name = '';
        $balanceMinor = null;

        foreach ($accs as $a) {
            if (!is_array($a)) continue;
            $id = (int)($a['account_id'] ?? $a['id'] ?? 0);
            if ($id <= 0) continue;
            $n = trim((string)($a['name'] ?? $a['title'] ?? ''));
            if ($n === '') continue;
            if (stripos($n, 'BIDV') !== false) { $accountId = $id; $name = $n; break; }
        }
        if ($accountId <= 0) {
            foreach ($accs as $a) {
                if (!is_array($a)) continue;
                $id = (int)($a['account_id'] ?? $a['id'] ?? 0);
                if ($id !== 8) continue;
                $accountId = 8;
                $name = trim((string)($a['name'] ?? $a['title'] ?? ''));
                break;
            }
        }

        if ($accountId > 0) {
            foreach ($accs as $a) {
                if (!is_array($a)) continue;
                $id = (int)($a['account_id'] ?? $a['id'] ?? 0);
                if ($id !== $accountId) continue;
                $name = $name !== '' ? $name : trim((string)($a['name'] ?? $a['title'] ?? ''));
                $bRaw = $a['balance'] ?? null;

                $hasDecimal = false;
                if (is_string($bRaw)) {
                    $t = trim((string)$bRaw);
                    $hasDecimal = (strpos($t, '.') !== false) || (strpos($t, ',') !== false);
                } elseif (is_float($bRaw)) {
                    $hasDecimal = true;
                }

                $val = null;
                if (is_int($bRaw)) $val = (float)$bRaw;
                elseif (is_float($bRaw)) $val = (float)$bRaw;
                elseif (is_string($bRaw)) {
                    $t = trim((string)$bRaw);
                    $t = str_replace(',', '.', $t);
                    if ($t !== '' && is_numeric($t)) $val = (float)$t;
                } elseif (is_numeric($bRaw)) {
                    $val = (float)$bRaw;
                }

                if ($val !== null) {
                    if ($hasDecimal) $balanceMinor = (int)round($val * 100);
                    else $balanceMinor = (int)(abs($val) >= 10000000 ? round($val) : round($val * 100));
                }
                break;
            }
        }
        echo json_encode([
            'ok' => true,
            'account_id' => $accountId,
            'name' => $name,
            'balance_minor' => $balanceMinor !== null ? (int)$balanceMinor : null,
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function employeeLookup() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    $userId = (int)($_GET['user_id'] ?? 0);
    if ($userId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $emps = $api->request('access.getEmployees', [], 'GET');
        if (!is_array($emps)) $emps = [];
        $name = '';
        foreach ($emps as $e) {
            if (!is_array($e)) continue;
            if ((int)($e['user_id'] ?? 0) === $userId) {
                $name = trim((string)($e['name'] ?? ''));
                break;
            }
        }
        echo json_encode(['ok' => true, 'user_id' => $userId, 'name' => $name], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

    public function payTips() {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    employees_require_write();

    $raw = file_get_contents('php://input');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $waiterId = (int)($j['waiter_id'] ?? 0);
    $tipsMinor = (int)($j['tips_minor'] ?? 0);
    $empName = trim((string)($j['employee_name'] ?? ''));
    if ($empName !== '') {
        $empName = preg_replace('/\s+/u', ' ', $empName);
        $empName = preg_replace('/[^\p{L}\p{N}\s\.\-\'"()]+/u', '', (string)$empName);
        $empName = trim((string)$empName);
        if (mb_strlen($empName, 'UTF-8') > 60) $empName = mb_substr($empName, 0, 60, 'UTF-8');
    }
    if ($waiterId <= 0 || $tipsMinor <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $amount = (int)round($tipsMinor / 100);
    if ($amount <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Bad request'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api = new \App\Classes\PosterAPI($this->posterToken);
        $now = date('Y-m-d H:i:s');
        $by = trim((string)($_SESSION['user_email'] ?? $_SESSION['user_name'] ?? ''));
        $comment = 'TIPS' . ($empName !== '' ? (' ' . $empName) : '') . ' ID=' . $waiterId . ($by !== '' ? (' by ' . $by) : '');
        $res = $api->request('finance.createTransactions', [
            'id' => (int)(time() * 1000 + random_int(0, 999)),
            'type' => 0,
            'category' => 4,
            'user_id' => 10,
            'amount_from' => $amount,
            'account_from' => 8,
            'date' => $now,
            'comment' => $comment,
        ], 'POST');
        echo json_encode(['ok' => true, 'created_id' => (int)$res, 'date' => $now, 'amount' => -abs($tipsMinor), 'waiter_id' => $waiterId], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
    }

}
