<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Payday3\Contracts\ActualBalanceRepositoryInterface;
use App\Payday3\Contracts\FinanceServiceInterface;
use App\Payday3\Contracts\FinanceTransferServiceInterface;
use App\Payday3\Contracts\GrabTopUpServiceInterface;
use App\Payday3\Contracts\IncomeFinanceLinkRepositoryInterface;
use App\Payday3\Contracts\MailServiceInterface;
use App\Payday3\Contracts\OutLinkRepositoryInterface;
use App\Payday3\Contracts\PosterBalanceServiceInterface;
use App\Payday3\Contracts\PosterCashShiftServiceInterface;
use App\Payday3\Contracts\PosterLookupServiceInterface;
use App\Payday3\Contracts\PosterSuppliesServiceInterface;
use App\Payday3\Http\Actions\InDataAction;
use App\Payday3\Http\JsonResponder;
use App\Payday3\Http\PageDataAssembler;
use App\Payday3\Services\PosterCashShiftReader;
use App\Payday3\Services\PosterCheckService;
use App\Payday3\Services\PosterPaymentMethodReader;
use App\Payday3\Services\PosterSupplyCatalog;
use App\Payday3\Services\PosterSupplyReader;

/** Payday3 — сверка денег дня. */
final class PaydayTools extends AbstractToolset
{
    /** Сервис чеков без сессии сайта (см. container.php). */
    public const CHECKS = 'mcp.checks';

    public function tools(): array
    {
        $p = ['payday'];
        return [
            new Tool('payday_day', 'Payday: приход за период',
                'Приход: платежи из банка (sepay), чеки Poster с оплатой картой (poster) и связи между ними (links). '
                . 'rowState — состояние каждой строки сверки. Период до 31 дня. Данные из базы сайта: последняя синхронизация, не прямой запрос в Poster.',
                $p, Args::RANGE,
                function (Args $a): array {
                    $day = InDataAction::shape($this->get(PageDataAssembler::class)->assemble($a->range()));
                    unset($day['sepayHidden']);
                    // В тексте перевода бывает имя гостя.
                    $day['sepay'] = array_map(static fn (array $s): array => array_diff_key($s, ['content' => 1]), $day['sepay']);
                    return $day;
                }),

            new Tool('payday_expenses', 'Payday: расход за период',
                'Расход: списания из писем банка BIDV (mail), финансовые транзакции Poster (finance) и связи между ними (links). '
                . 'is_vietnam=true — расход со счёта Vietnam Company, в итог расхода страницы не входит. income_links — банковские поступления, связанные с транзакциями Poster без чека.',
                $p, Args::RANGE,
                function (Args $a): array {
                    $range = $a->range();
                    return [
                        'range'        => $range->asArray(),
                        'mail'         => JsonResponder::shapes($this->get(MailServiceInterface::class)->fetch($range, false)),
                        'finance'      => JsonResponder::shapes($this->get(FinanceServiceInterface::class)->fetch($range)),
                        'links'        => JsonResponder::shapes($this->get(OutLinkRepositoryInterface::class)->listInRange($range)),
                        'income_links' => JsonResponder::shapes($this->get(IncomeFinanceLinkRepositoryInterface::class)->listInRange($range)),
                    ];
                }),

            new Tool('payday_balances', 'Payday: остатки на счетах',
                'Остатки: poster — сейчас в Poster, actual — последний введённый вручную факт на дату date или раньше.',
                $p, ['date' => ['type' => 'string', 'description' => 'Дата факта, ГГГГ-ММ-ДД. По умолчанию сегодня.']],
                function (Args $a): array {
                    $date = $a->date('date');
                    return [
                        'poster' => $this->get(PosterBalanceServiceInterface::class)->snapshot(),
                        'actual' => $this->get(ActualBalanceRepositoryInterface::class)->latestFor($date)?->toJsonShape(),
                    ];
                }),

            new Tool('payday_transfers', 'Payday: переводы Vietnam, Tips и Grab',
                'Карточка «Финансовые транзакции»: сколько нужно перевести на Vietnam Company и Tips (total_vnd), какие переводы уже есть в Poster (found) '
                . 'и что с пополнением Grab. Внимание: sum_minor — сотые доли донга, делите на 100.',
                $p, Args::RANGE,
                function (Args $a): array {
                    $range = $a->range();
                    $transfers = $this->get(FinanceTransferServiceInterface::class);
                    return [
                        'range'   => $range->asArray(),
                        'vietnam' => $transfers->vietnam($range),
                        'tips'    => $transfers->tips($range),
                        'grab'    => $this->get(GrabTopUpServiceInterface::class)->status($range),
                    ];
                }),

            new Tool('payday_cash_shifts', 'Payday: кассовые смены',
                'Кассовые смены Poster за период. С shift_id — операции одной смены.',
                $p, Args::RANGE + ['shift_id' => ['type' => 'integer', 'description' => 'Номер смены из списка.']],
                function (Args $a): array {
                    $shifts = $this->get(PosterCashShiftServiceInterface::class);
                    $id = $a->int('shift_id', 0);
                    return $id > 0 ? ['transactions' => $shifts->detail((string) $id)] : ['shifts' => $shifts->list($a->range())];
                }),

            new Tool('payday_supplies', 'Payday: поставки',
                'Поставки Poster за период и счета, с которых они оплачены.',
                $p, Args::RANGE,
                fn (Args $a) => $this->get(PosterSuppliesServiceInterface::class)->listWithAccounts($a->range())),

            new Tool('payday_supply', 'Payday: одна поставка',
                'Заголовок и позиции накладной Poster по её точному ID. Поля без подтверждённых денежных единиц опущены.',
                $p, ['supply_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => $this->get(PosterSupplyReader::class)->detail($a->int('supply_id')), ['supply_id']),

            new Tool('payday_supply_items', 'Payday: позиции поставки',
                'Позиции накладной Poster по ID. Поля *_minor содержат суммы в минимальных денежных единицах, без пересчёта.',
                $p, ['supply_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => $this->get(PosterSupplyReader::class)->ingredients($a->int('supply_id')), ['supply_id']),

            new Tool('payday_supply_catalog', 'Payday: справочник поставок',
                'Один из четырёх справочников Poster: поставщики, ингредиенты, склады, фасовки. Поиск по имени. '
                . 'Для следующей страницы передайте next_after_id как after_id.',
                $p, [
                    'kind' => ['type' => 'string', 'enum' => PosterSupplyCatalog::KINDS],
                    'search' => ['type' => 'string', 'maxLength' => 100],
                    'after_id' => ['type' => 'integer', 'minimum' => 1],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 100],
                ], fn (Args $a) => $this->get(PosterSupplyCatalog::class)->read(
                    $a->oneOf('kind', PosterSupplyCatalog::KINDS, ''),
                    $a->string('search'), $a->int('after_id', 0), $a->int('limit', 100),
                ), ['kind']),

            new Tool('payday_storage', 'Payday: один склад',
                'ID и название действующего склада по точному storage_id из справочника поставок.',
                $p, ['storage_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => ['storage' => $this->get(PosterSupplyCatalog::class)->storage($a->int('storage_id'))],
                ['storage_id']),

            new Tool('payday_ingredient', 'Payday: один ингредиент',
                'ID, название и единица видимого ингредиента по точному ingredient_id из справочника поставок.',
                $p, ['ingredient_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => ['ingredient' => $this->get(PosterSupplyCatalog::class)->ingredient($a->int('ingredient_id'))],
                ['ingredient_id']),

            new Tool('payday_pack', 'Payday: фасовка поставок',
                'ID, название, единица, количество и тип фасовки по точному pack_id из справочника поставок.',
                $p, ['pack_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => ['pack' => $this->get(PosterSupplyCatalog::class)->pack($a->int('pack_id'))],
                ['pack_id']),

            new Tool('payday_cash_shift', 'Payday: одна кассовая смена',
                'Сведения о смене Poster по точному cash_shift_id. Подтверждённые денежные поля приводятся к VND.',
                $p, ['cash_shift_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => ['shift' => $this->get(PosterCashShiftReader::class)->getShift($a->int('cash_shift_id'))],
                ['cash_shift_id']),

            new Tool('payday_cash_shift_transaction', 'Payday: одна операция смены',
                'Сведения об операции по точному ID. amount_vnd остаётся null, если масштаб tr_amount не установлен.',
                $p, ['cash_shift_transaction_id' => ['type' => 'integer', 'minimum' => 1]],
                fn (Args $a) => ['transaction' => $this->get(PosterCashShiftReader::class)->getTransaction(
                    $a->int('cash_shift_transaction_id'),
                )], ['cash_shift_transaction_id']),

            new Tool('payday_checks', 'Payday: чеки Poster',
                'Чеки за период с позициями: открытые (status 1), закрытые (2) и удалённые (3). С transaction_id — один чек.',
                $p, Args::RANGE + [
                    'transaction_id' => ['type' => 'integer', 'description' => 'Номер чека; ищется внутри периода.'],
                    'limit'          => ['type' => 'integer', 'description' => 'Сколько чеков вернуть. По умолчанию 50.'],
                ],
                function (Args $a): array {
                    /** @var PosterCheckService $checks */
                    $checks = $this->get(self::CHECKS);
                    $id = $a->int('transaction_id', 0);
                    return $id > 0 ? $checks->find($id, $a->range()) : ['checks' => $checks->listRecent($a->range(), $a->int('limit', 50))];
                }),

            new Tool('payday_payment_methods', 'Payday: способы оплаты',
                'ID и названия карточных и пользовательских способов оплаты в видимых закрытых чеках Payday за указанный период.',
                $p, Args::RANGE,
                fn (Args $a) => ['methods' => $this->get(PosterPaymentMethodReader::class)->list($a->range())]),

            new Tool('payday_payment_method', 'Payday: один способ оплаты',
                'ID и название способа оплаты по точному payment_method_id из закрытых чеков Payday за тот же период.',
                $p, Args::RANGE + ['payment_method_id' => ['type' => 'integer', 'minimum' => 1]],
                function (Args $a): array {
                    $id = $a->int('payment_method_id');
                    return ['method' => $this->get(PosterPaymentMethodReader::class)->detail($a->range(), $id)];
                }, ['payment_method_id']),

            new Tool('payday_finance_lookup', 'Payday: счета и категории',
                'Справочники Poster: номера и названия денежных счетов и категорий финансовых транзакций.',
                $p, [],
                fn () => [
                    'accounts'   => (object) $this->get(PosterLookupServiceInterface::class)->financeAccounts(),
                    'categories' => (object) $this->get(PosterLookupServiceInterface::class)->financeCategories(),
                ]),

            new Tool('payday_employees', 'Payday: сотрудники Poster',
                'Справочник для выбора на странице Payday: ID и имена сотрудников в Poster.',
                $p, [],
                fn () => ['employees' => self::employeeNames(
                    $this->get(PosterLookupServiceInterface::class)->employees(),
                )]),
        ];
    }

    /**
     * Из строки Poster берём только ID и имя: логин, телефон и роль сюда не идут.
     *
     * @return list<array{user_id: int, name: string}>
     */
    private static function employeeNames(array $rows): array
    {
        $employees = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? filter_var($row['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            $name = $id !== false && is_string($row['name'] ?? null) ? trim($row['name']) : '';
            if ($name !== '') {
                $employees[] = ['user_id' => $id, 'name' => $name];
            }
        }
        return $employees;
    }
}
