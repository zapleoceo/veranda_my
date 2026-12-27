<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Payday3\Contracts\PosterApiProviderInterface;

/** Чтение каталога Poster из раздела /admin/menu. */
final class MenuAdminTools extends AbstractToolset
{
    public function tools(): array
    {
        return [
            new Tool('menu_admin_product', 'Блюдо по ID',
                'Возвращает название, категорию и цех блюда или товара по его ID в Poster.',
                ['admin'],
                ['product_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID блюда или товара в Poster.']],
                fn (Args $args) => ['product' => $this->product($args->int('product_id'))],
                ['product_id']),
            new Tool('menu_admin_workshops', 'Цеха меню',
                'Возвращает ID и названия действующих цехов. Если передан ID, возвращает только этот цех.',
                ['admin'],
                ['workshop_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID цеха в Poster, если нужен один цех.']],
                fn (Args $args) => ['workshops' => $this->workshops(
                    $args->provided('workshop_id') ? $args->int('workshop_id') : 0,
                )]),
        ];
    }

    private function product(int $id): ?array
    {
        $row = $this->get(PosterApiProviderInterface::class)->client()->request('menu.getProduct', ['product_id' => $id]);
        if ($row === null || $row === []) {
            return null;
        }
        $product = self::identity($row, 'product_id', 'product_name', $id);
        return $product + [
            'category_id' => self::positiveId($row['menu_category_id'] ?? null),
            'workshop_id' => self::positiveId($row['workshop'] ?? null),
        ];
    }

    private function workshops(int $id): array
    {
        $poster = $this->get(PosterApiProviderInterface::class)->client();
        if ($id > 0) {
            $row = $poster->request('menu.getWorkshop', ['workshop_id' => $id]);
            $rows = $row === null || $row === [] ? [] : [$row];
        } else {
            $rows = $poster->request('menu.getWorkshops');
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException('Poster вернул некорректный список цехов.');
            }
        }

        $workshops = [];
        foreach ($rows as $row) {
            $workshop = self::identity($row, 'workshop_id', 'workshop_name', $id ?: null);
            if (in_array($row['delete'] ?? 0, [0, '0'], true)) {
                $workshops[] = $workshop;
            }
        }
        return $workshops;
    }

    private static function identity(mixed $row, string $idKey, string $nameKey, ?int $expectedId): array
    {
        $id = is_array($row) ? self::positiveId($row[$idKey] ?? null) : null;
        $name = is_array($row) ? ($row[$nameKey] ?? null) : null;
        if ($id === null || ($expectedId !== null && $id !== $expectedId) || !is_string($name)) {
            throw new \UnexpectedValueException('Poster вернул некорректную запись каталога меню.');
        }
        return [$idKey => $id, $nameKey => $name];
    }

    private static function positiveId(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false || is_bool($value) ? null : $id;
    }
}
