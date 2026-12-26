<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Infrastructure\Logger;
use App\Payday3\Contracts\FinanceServiceInterface;
use App\Payday3\Contracts\LocalSettingsRepositoryInterface;
use App\Payday3\Contracts\PosterApiProviderInterface;
use App\Payday3\Domain\DateRange;
use App\Payday3\Domain\FinanceMatchPolicy;
use App\Payday3\Domain\FinanceTransaction;
use App\Payday3\Domain\Money;

/**
 * Fetches Poster finance.getTransactions for the Andrey and Tips
 * accounts, deduped by transaction_id. Both account IDs come from
 * the injected LocalSettings repository — no payday2 import.
 *
 * The Vietnam Company account contributes its EXPENSES only: its incomes
 * are transfers from Andrey (already listed on that side) and Grab
 * top-ups, which have their own blocks on the page.
 *
 * Per-request memo (range + account): /out/finance and the OUT/income
 * auto-link paths running in the same request share one Poster call per
 * account. Nothing outlives the request — numbers stay live.
 */
final class FinancePosterService implements FinanceServiceInterface
{
    /** @var array<string, list<mixed>> */
    private array $memo = [];

    public function __construct(
        private readonly PosterApiProviderInterface       $poster,
        private readonly LocalSettingsRepositoryInterface $settings,
    ) {}

    /** @return list<FinanceTransaction> */
    public function fetch(DateRange $range): array
    {
        return $this->read($range, false);
    }

    /** @return list<FinanceTransaction> */
    public function fetchScoped(DateRange $range): array
    {
        return $this->read($range, true);
    }

    /** @return list<FinanceTransaction> */
    private function read(DateRange $range, bool $strict): array
    {
        $api = $this->poster->client();
        $cfg = $this->settings->load();

        $rows = [];
        // account_id, а НЕ account_type: в настройках лежат идентификаторы
        // счетов (1 = «Счет Андрея», 8 = «Tips»), а account_type принимает
        // только 1|2|3 (банк / карта / наличные).
        //
        // Что было: id подставлялся в account_type. Для счёта Андрея (1) это
        // случайно «работало» — тип 1 возвращает ВСЕ банковские счета разом,
        // включая Tips, поэтому чаевые попадали в выборку побочным эффектом.
        // Второй вызов с account_type=8 всегда падал с ошибкой 216 и молча
        // глотался catch'ем. Данные сходились только по совпадению: смени
        // счёт Андрея на счёт другого типа — и чаевые исчезли бы без следа.
        //
        // Проверено на проде (июль): account_type=1 → 312 строк (счета 1 и 8),
        // account_id=1 → 266, account_id=8 → 46. 266 + 46 = 312, то есть
        // выборка не меняется, но перестаёт зависеть от типа счёта и не
        // затягивает чужие счета того же типа.
        $vietnamId = $cfg->accountVietnamId;
        foreach (array_unique([$cfg->accountAndreyId, $cfg->accountTipsId, $vietnamId]) as $accountId) {
            if ((int) $accountId <= 0) continue;
            $key = ($strict ? 'scoped|' : '') . $range->from . '..' . $range->to . '|' . (int) $accountId;
            try {
                if (!isset($this->memo[$key])) {
                    $batch = $api->request('finance.getTransactions', [
                        'dateFrom'   => date('Ymd', strtotime($range->from)),
                        'dateTo'     => date('Ymd', strtotime($range->to)),
                        'account_id' => (int) $accountId,
                        'timezone'   => 'client',
                    ]);
                    if ($strict && !is_array($batch)) throw new \UnexpectedValueException('Недоступны транзакции Poster.');
                    $this->memo[$key] = is_array($batch) ? array_values($batch) : [];
                }
                if ($strict) self::validateScope($this->memo[$key], (int) $accountId, $range);
                $rows = array_merge($rows, $this->memo[$key]);
            } catch (\Throwable $e) {
                if ($strict) throw new \UnexpectedValueException('Не удалось подтвердить полный ответ Poster за выбранный период.');
                // Один счёт мог не ответить — второй всё ещё может дать данные.
                Logger::get()->warning('payday3.finance_fetch_failed', [
                    'account_id' => (int) $accountId,
                    'error'      => $e->getMessage(),
                ]);
            }
        }

        $out  = [];
        $seen = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            if ($strict && (int) ($r['delete'] ?? 0) !== 0) continue;
            $isVietnam = $vietnamId > 0
                && $vietnamId !== $cfg->accountAndreyId
                && $vietnamId !== $cfg->accountTipsId
                && (int)($r['account_id'] ?? 0) === $vietnamId;
            if ($isVietnam && !self::isExpense($r)) continue;
            $txId = (int)($r['transaction_id'] ?? 0);
            if ($txId > 0) {
                if (isset($seen[$txId])) continue;
                $seen[$txId] = true;
            }
            // Poster `finance.getTransactions` returns amount/balance
            // in cents (1 cent = 0.01 VND). Without the divide the
            // OUT-mode finance table rendered every figure 100× too
            // big.
            $out[] = new FinanceTransaction(
                transactionId: $txId,
                userId:        (int)($r['user_id']     ?? 0),
                categoryId:    (int)($r['category_id'] ?? 0),
                type:          (int)($r['type']        ?? 0),
                amount:        Money::vnd(Money::posterMinorToVnd($r['amount']  ?? 0)),
                balance:       Money::vnd(Money::posterMinorToVnd($r['balance'] ?? 0)),
                date:          (string)($r['date']     ?? ''),
                comment:       (string)($r['comment']  ?? ''),
                isVietnam:     $isVietnam,
            );
        }
        return $out;
    }

    /** @param list<mixed> $rows */
    private static function validateScope(array $rows, int $accountId, DateRange $range): void
    {
        foreach ($rows as $row) {
            $date = is_array($row) ? ($row['date'] ?? null) : null;
            if (!is_string($date)
                || !preg_match('/\A\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?\z/', $date)
                || substr($date, 0, 10) < $range->from || substr($date, 0, 10) > $range->to
                || filter_var($row['account_id'] ?? null, FILTER_VALIDATE_INT) !== $accountId
                || !filter_var($row['transaction_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                || filter_var($row['amount'] ?? null, FILTER_VALIDATE_INT) === false
            ) {
                throw new \UnexpectedValueException('Poster вернул транзакции вне запрошенного счёта, периода или формата.');
            }
        }
    }

    /**
     * Money spent, not moved to another Poster account.
     * @param array<string,mixed> $r
     */
    private static function isExpense(array $r): bool
    {
        return (float)($r['amount'] ?? 0) < 0
            && (int)($r['category_id'] ?? 0) !== FinanceMatchPolicy::CATEGORY_TRANSFERS;
    }
}
