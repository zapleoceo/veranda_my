<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\Caller;
use App\Mcp\Domain\ToolError;
use App\Mcp\Services\SelfOrderService;
use App\Mcp\Services\StaffOrderService;
use App\Delivery\Domain\GuestOrder;
use App\Delivery\Domain\PlaceOrderRequest;
use App\Order\Contracts\PosterLocationProviderInterface;
use App\Order\Contracts\PosterMenuProviderInterface;

/** Заказ менеджера: меню, столы, открытые чеки. */
final class OrderTools extends AbstractToolset
{
    public function tools(): array
    {
        $p    = ['neworder'];
        $json = static fn (object $o): array => $o->toJson();
        $staffFields = [
            'request_id' => ['type'=>'string','description'=>'Stable unique key, reuse on uncertain result.','minLength'=>8,'maxLength'=>64],
            'spot_id' => ['type'=>'integer','minimum'=>1],
            'table_id' => ['type'=>'integer','minimum'=>1],
            'client_id' => ['type'=>'integer','minimum'=>1,'description'=>'Guest ID from the authenticated profile check readback.'],
            'items' => ['type'=>'array','minItems'=>1,'maxItems'=>20,'items'=>[
                'type'=>'object','properties'=>[
                    'product_id'=>['type'=>'integer','minimum'=>1],
                    'count'=>['type'=>'integer','minimum'=>1,'maximum'=>50],
                    'modificator_id'=>['type'=>'integer','minimum'=>0],
                    'modifications'=>['type'=>'array','items'=>['type'=>'object','properties'=>['id'=>['type'=>'integer','minimum'=>1],'count'=>['type'=>'integer','minimum'=>1,'maximum'=>50]],'required'=>['id','count'],'additionalProperties'=>false]],
                    'comment'=>['type'=>'string','maxLength'=>300],
                ],'required'=>['product_id','count'],'additionalProperties'=>false,
            ]],
            'comment'=>['type'=>'string','maxLength'=>300],
            'max_total_vnd'=>['type'=>'integer','minimum'=>1,'description'=>'Maximum authorized menu price before discounts, VND.'],
        ];
        $staffRequired = ['request_id','spot_id','table_id','client_id','items','max_total_vnd'];
        return [
            new Tool('order_menu', 'Меню Poster',
                'Действующее меню из Poster: блюда, цены, модификаторы и категории.',
                $p, [
                    'search'      => ['type' => 'string', 'description' => 'Часть названия блюда. Без него вернётся всё меню.'],
                    'category_id' => ['type' => 'integer', 'description' => 'Только эта категория.'],
                ],
                function (Args $a) use ($json): array {
                    $menu   = $this->get(PosterMenuProviderInterface::class);
                    $search = mb_strtolower($a->string('search'));
                    $cat    = $a->int('category_id', 0);
                    $items  = array_filter($menu->fetchActiveProducts(), static fn ($i): bool =>
                        ($cat === 0 || $i->categoryId === $cat)
                        && ($search === '' || str_contains(mb_strtolower($i->name), $search)));
                    return [
                        'categories' => array_map($json, $menu->fetchCategories()),
                        'products'   => array_map([self::class, 'compact'], array_values($items)),
                    ];
                }),

            new Tool('order_locations', 'Залы и столы',
                'Заведения, залы и столы Poster с их номерами.',
                $p, [],
                fn () => array_map(static fn (array $list): array => array_map($json, $list),
                    $this->get(PosterLocationProviderInterface::class)->fetchAll())),

            new Tool('order_open_checks', 'Открытый чек привязанного гостя',
                'Адресный поиск единственного открытого чека привязанного гостя владельца токена. Вызовите без аргументов. При неопределённости задайте один вопрос, без записи.',
                $p, [
                    'spot_id'  => ['type' => 'integer', 'description' => 'Необязательная проверка заведения.'],
                    'table_id' => ['type' => 'integer', 'description' => 'Номер стола.'],
                ],
                fn (Args $a, Caller $caller) => $this->get(StaffOrderService::class)->openChecks(
                    $caller, $a->has('spot_id') ? $a->int('spot_id') : null, $a->has('table_id') ? $a->int('table_id') : null)),

            new Tool('order_pickup_create', 'Заказать самовывоз',
                'Новый личный заказ владельца токена через Delivery Bot/Mini App → Poster. Короткий комментарий, место только если явно названо. После создания проверьте order_pickup_status. Только после явного поручения пользователя. '
                . 'Не повторяйте вызов с новым request_id после ошибки или потери ответа; проверяйте order_pickup_status. '
                . 'Номера блюд из order_menu; оплата наличными при получении или собственным депозитом.',
                $p, [
                    'request_id' => ['type' => 'string', 'description' => 'Уникальный постоянный ключ для этого поручения (8–64 символа).'],
                    'items' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer', 'minimum' => 1],
                            'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                            'modificator_id' => ['type' => 'integer', 'minimum' => 0],
                            'modifications' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => ['id' => ['type' => 'integer', 'minimum' => 1], 'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]],
                                'required' => ['id', 'count'], 'additionalProperties' => false,
                            ]],
                            'comment' => ['type' => 'string', 'maxLength' => 300],
                        ],
                        'required' => ['product_id', 'count'],
                        'additionalProperties' => false,
                    ]],
                    'comment' => ['type' => 'string', 'maxLength' => 400],
                    'pay' => ['type' => 'string', 'enum' => ['cash', 'wallet']],
                    'max_total_vnd' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Максимальная согласованная сумма в донгах.'],
                ],
                function (Args $a, Caller $caller): array {
                    $items = $a->list('items');
                    foreach ($items as $row) {
                        if (!is_array($row) || array_diff_key($row, array_flip(['product_id', 'count', 'modificator_id', 'modifications', 'comment']))
                            || !is_int($row['product_id'] ?? null) || $row['product_id'] <= 0
                            || !is_int($row['count'] ?? null) || $row['count'] <= 0 || $row['count'] > 50
                            || (isset($row['modificator_id']) && (!is_int($row['modificator_id']) || $row['modificator_id'] < 0))) {
                            throw new ToolError('Нужны корректные product_id, count и необязательный modificator_id.');
                        }
                        if (array_key_exists('comment', $row) && (!is_string($row['comment']) || mb_strlen($row['comment']) > 300)) {
                            throw new ToolError('Некорректный комментарий позиции.');
                        }
                        $mods = $row['modifications'] ?? [];
                        if (!is_array($mods) || !array_is_list($mods)) throw new ToolError('Некорректные добавки.');
                        foreach ($mods as $mod) {
                            if (!is_array($mod) || array_diff_key($mod, array_flip(['id', 'count']))
                                || !is_int($mod['id'] ?? null) || $mod['id'] <= 0
                                || !is_int($mod['count'] ?? null) || $mod['count'] < 1 || $mod['count'] > 50) {
                                throw new ToolError('Некорректная добавка.');
                            }
                        }
                    }
                    $comment = $a->string('comment');
                    if (mb_strlen($comment) > PlaceOrderRequest::MAX_COMMENT) throw new ToolError('Комментарий слишком длинный.');
                    $request = PlaceOrderRequest::fromInput([
                        'items' => $items, 'mode' => GuestOrder::MODE_PICKUP,
                        'pay' => $a->oneOf('pay', ['cash', 'wallet'], ''),
                        'comment' => $comment,
                    ]);
                    return $this->get(SelfOrderService::class)->place(
                        $caller, $a->string('request_id'), $request, $a->int('max_total_vnd')
                    );
                }, ['request_id', 'items', 'pay', 'max_total_vnd'], readOnly: false),

            new Tool('order_pickup_status', 'Результат личного заказа',
                'Результат собственного запроса, включая проверку привязки гостя в Poster (guest_proof; unknown — поле недоступно). check_required означает, что нужно сверить заказ, а не повторять создание.',
                $p, ['request_id' => ['type' => 'string']],
                fn (Args $a, Caller $caller) => $this->get(SelfOrderService::class)->status($caller, $a->string('request_id')),
                ['request_id']),

            new Tool('order_guest_lookup', 'Guest lookup', 'Manager directory for staff_create only. Names never authorize access to checks. Find matching guest names and IDs. Refine the name when requested; never select an ambiguous guest.', $p,
                ['name'=>['type'=>'string','minLength'=>3,'maxLength'=>120]],
                fn (Args $a, Caller $c) => $this->get(StaffOrderService::class)->lookup($c, $a->string('name')), ['name']),
            new Tool('order_staff_create', 'Create table order', 'Manager-only workflow for an explicitly requested dine-in manager operation. For a new personal order use order_pickup_create; for an addition use order_staff_append; never repeat with a new key after uncertainty. Does not pay or charge deposit.', $p,
                array_replace($staffFields, ['client_id'=>['type'=>'integer','minimum'=>1,'description'=>'Exact existing guest ID from order_guest_lookup.']]),
                fn (Args $a, Caller $c) => $this->get(StaffOrderService::class)->create($c,$a->string('request_id'),$a->int('spot_id'),$a->int('table_id'),$a->int('client_id'),$a->list('items'),$a->string('comment'),$a->int('max_total_vnd')),
                $staffRequired, readOnly:false),
            new Tool('order_staff_append', 'Append to existing check', 'Add dishes to an exact open check for the specified table and guest. Read order_open_checks for the authenticated linked guest first. If empty, ambiguous, or unproven, ask one question without writing. Never replace an addition with a new order. On uncertainty read order_staff_status with the same request_id. Does not change payment or deposit.', $p,
                $staffFields + ['transaction_id'=>['type'=>'integer','minimum'=>1]],
                fn (Args $a, Caller $c) => $this->get(StaffOrderService::class)->append($c,$a->string('request_id'),$a->int('spot_id'),$a->int('table_id'),$a->int('transaction_id'),$a->int('client_id'),$a->list('items'),$a->string('comment'),$a->int('max_total_vnd')),
                [...$staffRequired,'transaction_id'], readOnly:false),
            new Tool('order_staff_status', 'Table order status', 'Read own existing request receipt without writing to Poster. not_sent permits the same request ID retry. check_required means reconcile; never retry with a new key.', $p,
                ['request_id'=>['type'=>'string']],
                fn (Args $a, Caller $c) => $this->get(StaffOrderService::class)->status($c,$a->string('request_id')), ['request_id']),
        ];
    }

    /** Без картинок и пустых полей: полное меню иначе не помещается в ответ клиента. */
    private static function compact(object $item): array
    {
        return array_filter(
            array_diff_key($item->toJson(), array_flip(['photo', 'sort', 'hidden'])),
            static fn (mixed $v): bool => $v !== [] && $v !== false,
        );
    }
}
