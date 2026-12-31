<?php

declare(strict_types=1);

namespace Tests\Unit\Delivery\Support;

use App\Delivery\Contracts\DishVisibilityInterface;
use App\Infrastructure\Database;

/**
 * In-memory stand-in for the one table DishStopService uses. Understands
 * just its SQL shapes: WHERE «a=? AND b>? AND c<=? AND d IS NULL AND m='x'»,
 * ORDER BY id [DESC], INSERT … ON DUPLICATE (request_id), UPDATE SET … WHERE.
 */
final class FakeHoldsDb extends Database
{
    /** @var array<int,array<string,mixed>> */
    public array $rows = [];
    public bool $missing = false;
    public array $locks = [];

    public function __construct() {}

    public function t(string $baseName): string { return $baseName; }

    public function transaction(callable $fn): mixed
    {
        $before = $this->rows;
        try { return $fn(); }
        catch (\Throwable $e) { $this->rows = $before; throw $e; }
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $sql = trim(preg_replace('/\s+/', ' ', $sql));
        if (preg_match('/^(CREATE|ALTER)/', $sql)) return new FakeStmt([], 0);
        if ($sql === 'SELECT GET_LOCK(?, ?)') {
            $name = $params[0];
            if (isset($this->locks[$name])) return new FakeStmt([[0]], 1);
            $this->locks[$name] = true;
            return new FakeStmt([[1]], 1);
        }
        if ($sql === 'SELECT RELEASE_LOCK(?)') {
            unset($this->locks[$params[0]]);
            return new FakeStmt([[1]], 1);
        }
        if (str_starts_with($sql, 'SELECT')) {
            if ($this->missing) throw new class('missing') extends \PDOException { protected $code = '42S02'; };
            preg_match('/ WHERE (.+?)(?: ORDER BY| LIMIT|$)/', $sql, $w);
            $rows = array_values(array_filter($this->rows, fn($r) => $this->match($r, $w[1] ?? '', $params)));
            if (str_contains($sql, 'ORDER BY id DESC')) $rows = array_reverse($rows);
            if (preg_match('/ LIMIT (\d+)/', $sql, $l)) $rows = array_slice($rows, 0, (int)$l[1]);
            return new FakeStmt($rows, count($rows));
        }
        if (str_starts_with($sql, 'INSERT')) {
            preg_match('/\(([^)]+)\) VALUES/', $sql, $m);
            $row = array_combine(array_map('trim', explode(',', $m[1])), $params);
            foreach ($this->rows as $r) if ($r['request_id'] === $row['request_id']) return new FakeStmt([], 0);
            $row += ['id' => count($this->rows) + 1, 'ended_by' => null, 'restored_ts' => null, 'restore_error' => null,
                'pos_state' => null, 'revision' => 0, 'origin' => null, 'pos_checked_ts' => null];
            $this->rows[$row['id']] = $row;
            return new FakeStmt([], 1);
        }
        if (preg_match('/^UPDATE \w+ SET (.+?) WHERE (.+)$/', $sql, $m)) {
            $sets = array_map('trim', explode(',', $m[1]));
            $setParams = array_slice($params, 0, substr_count($m[1], '?'));
            $whereParams = array_slice($params, count($setParams));
            $n = 0;
            foreach ($this->rows as $id => $r) {
                if (!$this->match($r, $m[2], $whereParams)) continue;
                $i = 0;
                foreach ($sets as $s) {
                    [$col, $val] = array_map('trim', explode('=', $s, 2));
                    $this->rows[$id][$col] = $val === '?' ? $setParams[$i++] : null;
                }
                $n++;
            }
            return new FakeStmt([], $n);
        }
        throw new \LogicException('unexpected SQL: ' . $sql);
    }

    private function match(array $row, string $where, array $params): bool
    {
        if ($where === '') return true;
        $i = 0;
        foreach (explode(' AND ', $where) as $cond) {
            if (preg_match('/^(\w+) IS NULL$/', $cond, $m)) { if (($row[$m[1]] ?? null) !== null) return false; continue; }
            if (preg_match('/^(\w+) IS NOT NULL$/', $cond, $m)) { if (($row[$m[1]] ?? null) === null) return false; continue; }
            if (!preg_match("/^(\\w+)\\s*(=|>|<=|<)\\s*(\\?|'[^']*'|[0-9]+)$/", $cond, $m)) throw new \LogicException('unexpected condition: ' . $cond);
            $v = $m[3] === '?' ? $params[$i++] : trim($m[3], "'");
            $ok = match ($m[2]) { '=' => $row[$m[1]] !== null && (string)$row[$m[1]] === (string)$v, '>' => $row[$m[1]] > $v, '<=' => $row[$m[1]] <= $v, '<' => $row[$m[1]] < $v };
            if (!$ok) return false;
        }
        return true;
    }
}

final class FakeStmt extends \PDOStatement
{
    public function __construct(private array $out, private int $n) {}
    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->out; }
    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { return $this->out[0] ?? false; }
    public function fetchColumn(int $column = 0): mixed { return array_values($this->out[0] ?? [])[$column] ?? false; }
    public function rowCount(): int { return $this->n; }
}

/** The Poster register: dish id => visible. */
class FakeRegister implements DishVisibilityInterface
{
    /** @var array<int,bool> */
    public array $visible = [];
    public array $globallyHidden = [];
    /** @var int[] simple products (type 3) */
    public array $products = [];
    public bool $down = false;
    public int $writes = 0;

    public function state(int $productId): array
    {
        if ($this->down) throw new \RuntimeException('poster down');
        $global = in_array($productId, $this->globallyHidden, true);
        return ['dish' => !in_array($productId, $this->products, true), 'visible' => !$global && ($this->visible[$productId] ?? true),
            'globally_hidden' => $global];
    }

    public function setVisible(int $productId, bool $visible): void
    {
        if ($this->down) throw new \RuntimeException('poster down');
        $this->writes++;
        $this->visible[$productId] = $visible;
    }
}
