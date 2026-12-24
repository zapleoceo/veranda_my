<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Order\Contracts\OpenChecksProviderInterface;
use App\Order\Contracts\PosterLocationProviderInterface;
use App\Order\Contracts\PosterMenuProviderInterface;

/** Заказ менеджера: меню, столы, открытые чеки. */
final class OrderTools extends AbstractToolset
{
    public function tools(): array
    {
        $p    = ['neworder'];
        $json = static fn (object $o): array => $o->toJson();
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

            new Tool('order_open_checks', 'Открытые чеки стола',
                'Открытые чеки на одном столе. Номера заведения и стола — из order_locations.',
                $p, [
                    'spot_id'  => ['type' => 'integer', 'description' => 'Номер заведения. По умолчанию 1.'],
                    'table_id' => ['type' => 'integer', 'description' => 'Номер стола.'],
                ],
                fn (Args $a) => ['checks' => array_map($json,
                    $this->get(OpenChecksProviderInterface::class)->fetchForTable($a->int('spot_id', 1), $a->int('table_id')))],
                ['table_id']),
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
