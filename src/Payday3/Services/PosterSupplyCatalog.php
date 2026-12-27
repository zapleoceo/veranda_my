<?php

declare(strict_types=1);

namespace App\Payday3\Services;

use App\Payday3\Contracts\PosterApiProviderInterface;

/** Narrow projections of the Poster directories used to read supplies. */
final class PosterSupplyCatalog
{
    public const KINDS = ['suppliers', 'ingredients', 'storages', 'packs'];

    private const DIRECTORIES = [
        'suppliers' => ['storage.getSuppliers', 'supplier_id', 'supplier_name', null],
        'ingredients' => ['menu.getIngredients', 'ingredient_id', 'ingredient_name', 'ingredient_unit'],
        'storages' => ['storage.getStorages', 'storage_id', 'storage_name', null],
        'packs' => ['storage.getPacks', 'pack_id', 'name', 'unit'],
    ];

    public function __construct(private readonly PosterApiProviderInterface $poster) {}

    /** @return array{kind:string, items:list<array<string,mixed>>, next_after_id:?int} */
    public function read(string $kind, string $search, int $afterId, int $limit): array
    {
        if (!isset(self::DIRECTORIES[$kind])) {
            throw new \InvalidArgumentException('Неизвестный справочник поставок.');
        }
        if ($afterId < 0 || $limit < 1 || $limit > 200 || mb_strlen($search) > 100) {
            throw new \InvalidArgumentException('Неверный поиск, курсор или размер страницы справочника.');
        }

        [$method, $idKey, $nameKey, $unitKey] = self::DIRECTORIES[$kind];
        $rows = $this->poster->client()->request($method, [], 'GET');
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Poster did not return a directory list.');
        }

        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('Poster returned an invalid directory entry.');
            }
            if (self::hiddenOrDeleted($row, $kind === 'ingredients')) {
                continue;
            }
            $basePack = $kind === 'packs' && self::isBasePack($row);
            [$id, $name] = self::identity($row, $idKey, $nameKey, $basePack);
            if ($id <= $afterId || ($search !== '' && mb_stripos($name, $search) === false)) {
                continue;
            }
            if ($kind === 'packs') {
                $item = self::packItem($row, $id, $name);
            } else {
                $item = ['id' => $id, 'name' => trim($name)];
                if ($unitKey !== null) {
                    $item['unit'] = self::unit($row[$unitKey] ?? null);
                }
            }
            if (isset($items[$id]) && $items[$id] !== $item) {
                throw new \UnexpectedValueException('Poster returned conflicting directory entries for the same ID.');
            }
            $items[$id] = $item;
        }

        ksort($items, SORT_NUMERIC);
        $page = array_slice(array_values($items), 0, $limit);

        return [
            'kind' => $kind,
            'items' => $page,
            'next_after_id' => count($items) > $limit ? $page[array_key_last($page)]['id'] : null,
        ];
    }

    /** @return array{id:int,name:string}|null */
    public function storage(int $storageId): ?array
    {
        $row = $this->poster->client()->request('storage.getStorage', ['storage_id' => $storageId], 'GET');
        if ($row === null || $row === []) {
            return null;
        }
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Poster returned an invalid storage entry.');
        }
        [$id, $name] = self::identity($row, 'storage_id', 'storage_name');
        if ($id !== $storageId) {
            throw new \UnexpectedValueException('Poster returned a different storage ID.');
        }
        return (int)($row['delete'] ?? 0) === 1 ? null : ['id' => $id, 'name' => trim($name)];
    }

    /** @return array{id:int,name:string,unit:?string}|null */
    public function ingredient(int $ingredientId): ?array
    {
        [, $idKey, $nameKey, $unitKey] = self::DIRECTORIES['ingredients'];
        $row = $this->poster->client()->request('menu.getIngredient', [$idKey => $ingredientId], 'GET');
        if ($row === null || $row === [] || $row === ['response' => null]) {
            return null;
        }
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Poster returned an invalid ingredient entry.');
        }
        [$id, $name] = self::identity($row, $idKey, $nameKey);
        if ($id !== $ingredientId) {
            throw new \UnexpectedValueException('Poster returned a different ingredient ID.');
        }
        if (self::hiddenOrDeleted($row, true)) {
            return null;
        }
        return ['id' => $id, 'name' => trim($name), 'unit' => self::unit($row[$unitKey] ?? null)];
    }

    /** @return array{id:int,name:?string,unit:?string,quantity:?string,type:?string}|null */
    public function pack(int $packId): ?array
    {
        [, $idKey, $nameKey] = self::DIRECTORIES['packs'];
        $row = $this->poster->client()->request('storage.getPack', [$idKey => $packId], 'GET');
        if ($row === null || $row === [] || $row === ['response' => null]) {
            return null;
        }
        if (!is_array($row)) {
            throw new \UnexpectedValueException('Poster returned an invalid pack entry.');
        }
        [$id, $name] = self::identity($row, $idKey, $nameKey, self::isBasePack($row));
        if ($id !== $packId) {
            throw new \UnexpectedValueException('Poster returned a different pack ID.');
        }
        return self::hiddenOrDeleted($row, false) ? null : self::packItem($row, $id, $name);
    }

    private static function isBasePack(array $row): bool
    {
        return in_array($row['type'] ?? null, [0, '0'], true);
    }

    /** @return array{id:int,name:?string,unit:?string,quantity:?string,type:?string} */
    private static function packItem(array $row, int $id, string $name): array
    {
        $count = $row['count'] ?? null;
        $name = trim($name);
        return [
            'id' => $id,
            'name' => $name !== '' ? $name : null,
            'unit' => self::unit($row['unit'] ?? null),
            'quantity' => is_numeric($count) && is_finite((float)$count) && (float)$count > 0
                ? (string)$count : null,
            'type' => match ($row['type'] ?? null) {
                0, '0' => 'base',
                1, '1' => 'custom',
                default => null,
            },
        ];
    }

    private static function hiddenOrDeleted(array $row, bool $checkHidden): bool
    {
        return (int)($row['delete'] ?? 0) === 1 || ($checkHidden && (int)($row['hidden'] ?? 0) === 1);
    }

    private static function unit(mixed $value): ?string
    {
        return in_array($value, ['kg', 'p', 'l'], true) ? $value : null;
    }

    /** @return array{int,string} */
    private static function identity(array $row, string $idKey, string $nameKey, bool $allowEmptyName = false): array
    {
        $rawId = $row[$idKey] ?? null;
        $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = $row[$nameKey] ?? null;
        if ((!is_int($rawId) && !is_string($rawId)) || $id === false || !is_string($name)
            || (trim($name) === '' && !$allowEmptyName)) {
            throw new \UnexpectedValueException('Poster directory entry has no valid ID or name.');
        }
        return [$id, $name];
    }
}
