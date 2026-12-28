<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Infrastructure\Database;
use App\Mcp\Domain\Args;
use App\Mcp\Domain\Tool;
use App\Mcp\Domain\ToolError;
use App\Payday3\Contracts\PosterApiProviderInterface;

/** Чтение каталога из раздела /admin/menu: Poster и позиции меню сайта. */
final class MenuAdminTools extends AbstractToolset
{
    private const ITEMS_PER_PAGE = 50;
    private const LANGUAGES = ['ru', 'en', 'vn', 'ko'];

    public function tools(): array
    {
        return [
            new Tool('menu_admin_items', 'Позиции меню сайта',
                'Список и поиск действующих позиций меню: название и цена из Poster, цех и категория, статус публикации на сайте и переводы. По 50 на странице.',
                ['admin'],
                [
                    'search' => ['type' => 'string', 'description' => 'Часть названия или перевода на любом языке, либо часть ID в Poster.'],
                    'status' => ['type' => 'string', 'enum' => ['all', 'published', 'unpublished'], 'description' => 'По умолчанию all.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Номер страницы, по умолчанию 1.'],
                ],
                fn (Args $args) => $this->items(
                    $args->string('search'),
                    $args->oneOf('status', ['all', 'published', 'unpublished'], 'all'),
                    $args->int('page', 1),
                )),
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
            new Tool('menu_admin_categories', 'Категории меню',
                'Возвращает ID и названия видимых категорий товаров. Если указан ID, возвращает только эту категорию.',
                ['admin'],
                ['category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID категории товаров в Poster.']],
                fn (Args $args) => ['categories' => $this->categories(
                    $args->provided('category_id') ? $args->int('category_id') : 0,
                )]),
            new Tool('menu_admin_ingredient_categories', 'Категории ингредиентов',
                'Возвращает ID и названия категорий ингредиентов Poster для выбора категории.',
                ['admin'], [],
                fn () => ['categories' => $this->ingredientCategories()]),
            new Tool('menu_admin_ingredient_category', 'Категория ингредиентов',
                'Возвращает ID и название категории ингредиентов по её ID в Poster.',
                ['admin'],
                ['category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID категории ингредиентов в Poster.']],
                fn (Args $args) => ['category' => $this->ingredientCategory($args->int('category_id'))],
                ['category_id']),
            new Tool('menu_admin_prepacks', 'Полуфабрикаты меню',
                'Возвращает ID и названия полуфабрикатов из действующего меню. Если указан ID, возвращает один полуфабрикат.',
                ['admin'],
                ['product_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID полуфабриката в Poster.']],
                fn (Args $args) => ['prepacks' => $this->prepacks(
                    $args->provided('product_id') ? $args->int('product_id') : 0,
                )]),
        ];
    }

    /** @return array{total:int, page:int, pages:int, items:list<array<string,mixed>>} */
    private function items(string $search, string $status, int $page): array
    {
        if (mb_strlen($search) > 100 || $page > 100000) {
            throw new ToolError('Слишком длинный поиск или слишком большой номер страницы.');
        }
        $db = $this->get(Database::class);
        $pmi = $db->t('poster_menu_items');
        $mi = $db->t('menu_items');
        $tr = $db->t('menu_item_tr');

        $from = "FROM {$pmi} pmi LEFT JOIN {$mi} mi ON mi.poster_item_id = pmi.id";
        $where = ['pmi.is_active = 1'];
        $params = [];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = "(pmi.name_raw LIKE ? OR CAST(pmi.poster_id AS CHAR) LIKE ?
                OR EXISTS (SELECT 1 FROM {$tr} s WHERE s.item_id = mi.id AND s.title LIKE ?))";
            $params = [$like, $like, $like];
        }
        if ($status !== 'all') {
            $where[] = 'COALESCE(mi.is_published, 0) = ' . ($status === 'published' ? '1' : '0');
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) $db->query("SELECT COUNT(*) {$from} WHERE {$whereSql}", $params)->fetchColumn();
        $limit = self::ITEMS_PER_PAGE;
        $offset = ($page - 1) * $limit;
        $rows = $db->query(
            "SELECT pmi.poster_id, pmi.name_raw, pmi.price_raw, pmi.station_name,
                    COALESCE(NULLIF(pmi.sub_category_name, ''), pmi.main_category_name, '') AS category_name,
                    COALESCE(mi.is_published, 0) AS is_published, mi.id AS menu_item_id, mi.category_id
             {$from} WHERE {$whereSql}
             ORDER BY pmi.name_raw ASC, pmi.poster_id ASC LIMIT {$limit} OFFSET {$offset}",
            $params
        )->fetchAll();

        $translations = $this->translations(array_values(array_filter(
            array_map(static fn (array $row): int => (int) $row['menu_item_id'], $rows)
        )));

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'product_id' => (int) $row['poster_id'],
                'name' => (string) $row['name_raw'],
                'price_vnd' => $row['price_raw'] === null ? null : (int) round((float) $row['price_raw']),
                'workshop_name' => (string) $row['station_name'],
                'category_name' => (string) $row['category_name'],
                'site_category_id' => self::positiveId($row['category_id']),
                'published' => (int) $row['is_published'] === 1,
                'translations' => (object) ($translations[(int) $row['menu_item_id']] ?? []),
            ];
        }
        return ['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $limit)), 'items' => $items];
    }

    /**
     * @param list<int> $itemIds
     * @return array<int, array<string, array{title:string, description:string}>>
     */
    private function translations(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $db = $this->get(Database::class);
        $marks = implode(',', array_fill(0, count($itemIds), '?'));
        $rows = $db->query(
            "SELECT item_id, lang, title, description FROM {$db->t('menu_item_tr')} WHERE item_id IN ({$marks}) ORDER BY item_id, lang",
            $itemIds
        )->fetchAll();

        $translations = [];
        foreach ($rows as $row) {
            if (in_array($row['lang'], self::LANGUAGES, true)) {
                $translations[(int) $row['item_id']][$row['lang']] = [
                    'title' => (string) $row['title'],
                    'description' => (string) $row['description'],
                ];
            }
        }
        return $translations;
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
        $workshops = [];
        foreach ($this->rows($id, 'workshop_id', 'menu.getWorkshop', 'menu.getWorkshops') as $row) {
            $workshop = self::identity($row, 'workshop_id', 'workshop_name', $id ?: null);
            if (in_array($row['delete'] ?? 0, [0, '0'], true)) {
                $workshops[] = $workshop;
            }
        }
        return $workshops;
    }

    private function categories(int $id): array
    {
        $categories = [];
        foreach ($this->rows($id, 'category_id', 'menu.getCategory', 'menu.getCategories') as $row) {
            $category = self::identity($row, 'category_id', 'category_name', $id ?: null);
            if (in_array($row['category_hidden'] ?? 0, [0, '0'], true)
                && in_array($row['delete'] ?? 0, [0, '0'], true)) {
                $categories[] = $category;
            }
        }
        return $categories;
    }

    private function ingredientCategory(int $id): ?array
    {
        $poster = $this->get(PosterApiProviderInterface::class)->client();
        $row = $poster->request('menu.getCategoryIngredients', ['category_id' => $id]);
        if ($row === null || $row === []) {
            return null;
        }
        return self::ingredientCategoryIdentity($row, $id);
    }

    /** @return list<array{category_id: int, category_name: string}> */
    private function ingredientCategories(): array
    {
        $categories = [];
        foreach ($this->rows(0, 'category_id', 'menu.getCategoryIngredients', 'menu.getCategoriesIngredients') as $row) {
            $category = self::ingredientCategoryIdentity($row, null);
            $id = $category['category_id'];
            if (isset($categories[$id])) {
                throw new \UnexpectedValueException('Poster вернул повторяющийся ID категории ингредиентов.');
            }
            $categories[$id] = $category;
        }
        return array_values($categories);
    }

    private static function ingredientCategoryIdentity(mixed $row, ?int $expectedId): array
    {
        if (is_array($row)) {
            // Poster documents category_name and uses name in its response example.
            $row['category_name'] ??= $row['name'] ?? null;
        }
        return self::identity($row, 'category_id', 'category_name', $expectedId);
    }

    /** @return list<array{product_id: int, product_name: string}> */
    private function prepacks(int $id): array
    {
        $visible = $this->visiblePrepackNames($id);
        if ($visible === []) {
            return [];
        }

        $prepacks = [];
        foreach ($this->rows($id, 'product_id', 'menu.getPrepack', 'menu.getPrepacks') as $row) {
            if ($id === 0) {
                $listedId = is_array($row) ? self::positiveId($row['product_id'] ?? null) : null;
                if ($listedId === null || !isset($visible[$listedId])) {
                    continue;
                }
            }
            $prepack = self::identity($row, 'product_id', 'product_name', $id ?: null);
            $productId = $prepack['product_id'];
            if (isset($visible[$productId]) && $visible[$productId] === trim($prepack['product_name'])) {
                $prepacks[$productId] = ['product_id' => $productId, 'product_name' => $visible[$productId]];
            }
        }
        return array_values($prepacks);
    }

    /** @return array<int, string> */
    private function visiblePrepackNames(int $id): array
    {
        $db = $this->get(Database::class);
        $table = $db->t('poster_menu_items');
        $sql = "SELECT poster_id, name_raw,
                       CASE WHEN JSON_VALID(raw_json) THEN JSON_EXTRACT(raw_json, '$.type') END AS poster_type
                FROM {$table} WHERE is_active = 1";
        $rows = $db->query($sql . ($id > 0 ? ' AND poster_id = ?' : ''), $id > 0 ? [$id] : [])->fetchAll();

        $visible = [];
        foreach ($rows as $row) {
            $productId = self::positiveId($row['poster_id']);
            $name = trim((string) $row['name_raw']);
            $type = json_decode((string) $row['poster_type']);
            if ($productId !== null && $name !== '' && in_array($type, [1, '1'], true)) {
                $visible[$productId] = $name;
            }
        }
        return $visible;
    }

    private function rows(int $id, string $idKey, string $detailMethod, string $listMethod): array
    {
        $poster = $this->get(PosterApiProviderInterface::class)->client();
        if ($id > 0) {
            $row = $poster->request($detailMethod, [$idKey => $id]);
            return $row === null || $row === [] ? [] : [$row];
        }
        $rows = $poster->request($listMethod);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Poster вернул некорректный список каталога меню.');
        }
        return $rows;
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
