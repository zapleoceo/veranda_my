<?php

declare(strict_types=1);

use App\Delivery\Services\BusinessLunchCalendar;
use App\Delivery\Services\BusinessLunchMenu;
use App\Infrastructure\Config;
use App\Infrastructure\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$workshop = $argv[1] ?? '';
$apply = ($argv[2] ?? null) === '--apply';
if (!preg_match('/\A--workshop-id=([1-9]\d*)\z/', $workshop, $match) || $argc !== ($apply ? 3 : 2)) {
    fwrite(STDERR, "Usage: php scripts/menu/publish_business_lunch.php --workshop-id=ID [--apply]\n");
    exit(2);
}

require __DIR__ . '/../../vendor/autoload.php';
Config::load(__DIR__ . '/../../.env');
if ($apply && !BusinessLunchMenu::enabled()) {
    fwrite(STDERR, "Enable BUSINESS_LUNCH_SCHEDULE before publishing the five menu entries.\n");
    exit(1);
}
$db = Database::getInstance();
$workshopId = (int)$match[1];
$ids = array_values(BusinessLunchCalendar::DISHES);
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$label = BusinessLunchMenu::LABELS['ru'];
$posterStation = 2;
$posterCategory = 52;
$customBase = 900000; // Local site categories use IDs above this boundary.
$mw = $db->t('menu_workshops');
$mwTr = $db->t('menu_workshop_tr');
$mc = $db->t('menu_categories');
$mcTr = $db->t('menu_category_tr');
$pmi = $db->t('poster_menu_items');
$mi = $db->t('menu_items');

try {
    $plan = $db->transaction(function () use (
        $db, $apply, $workshopId, $ids, $placeholders, $label, $posterStation, $posterCategory,
        $customBase, $mw, $mwTr, $mc, $mcTr, $pmi, $mi,
    ): array {
        $lock = $apply ? ' FOR UPDATE' : '';
        $section = $db->query(
            "SELECT w.id FROM {$mw} w JOIN {$mwTr} tr ON tr.workshop_id = w.id AND tr.lang = 'ru'
             WHERE w.id = ? AND w.show_on_site = 1 AND tr.name <> ''" . $lock,
            [$workshopId],
        )->fetchColumn();
        if (!$section) throw new RuntimeException('The selected workshop is not visible on the site.');

        $products = $db->query(
            "SELECT id, poster_id FROM {$pmi} WHERE poster_id IN ({$placeholders})
                AND station_id = ? AND (main_category_id = ? OR sub_category_id = ?)
                ORDER BY poster_id" . $lock,
            [...$ids, $posterStation, $posterCategory, $posterCategory],
        )->fetchAll();
        if (count($products) !== count($ids)) {
            throw new RuntimeException('All five dishes must exist in the local mirror and belong to the approved Poster station and category.');
        }

        $categories = $db->query(
            "SELECT c.id, c.workshop_id, c.poster_id FROM {$mc} c
             LEFT JOIN {$mcTr} tr ON tr.category_id = c.id AND tr.lang = 'ru'
             WHERE c.name_raw = ? OR tr.name = ?" . $lock,
            [$label, $label],
        )->fetchAll();
        $category = $categories[0] ?? null;
        if (count($categories) > 1 || ($category !== null &&
            ((int)$category['workshop_id'] !== $workshopId || (int)$category['poster_id'] <= $customBase))) {
            throw new RuntimeException('The lunch category is ambiguous or is not local to the selected workshop.');
        }
        $categoryId = $category === null ? null : (int)$category['id'];
        if ($categoryId !== null && $db->query(
            "SELECT i.id FROM {$mi} i JOIN {$pmi} p ON p.id = i.poster_item_id
             WHERE i.category_id = ? AND p.poster_id NOT IN ({$placeholders}) LIMIT 1" . $lock,
            [$categoryId, ...$ids],
        )->fetchColumn()) {
            throw new RuntimeException('The lunch category contains other products.');
        }
        if ($apply) {
            if ($categoryId === null) {
                $last = (int)$db->query(
                    "SELECT poster_id FROM {$mc} WHERE poster_id > ? ORDER BY poster_id DESC LIMIT 1 FOR UPDATE",
                    [$customBase],
                )->fetchColumn();
                $db->query(
                    "INSERT INTO {$mc} (poster_id, workshop_id, name_raw, show_on_site) VALUES (?, ?, ?, 1)",
                    [max($last, $customBase) + 1, $workshopId, $label],
                );
                $categoryId = (int)$db->getPdo()->lastInsertId();
            } else {
                $db->query("UPDATE {$mc} SET show_on_site = 1 WHERE id = ?", [$categoryId]);
            }
            foreach (BusinessLunchMenu::LABELS as $lang => $name) {
                $db->query(
                    "INSERT INTO {$mcTr} (category_id, lang, name) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE name = VALUES(name)",
                    [$categoryId, $lang, $name],
                );
            }
            foreach ($products as $product) {
                $db->query(
                    "INSERT INTO {$mi} (poster_item_id, category_id, is_published) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE category_id = VALUES(category_id), is_published = 1",
                    [(int)$product['id'], $categoryId],
                );
            }
        }
        return [
            'mode' => $apply ? 'applied' : 'dry-run',
            'workshop_id' => $workshopId,
            'category_id' => $categoryId,
            'names' => BusinessLunchMenu::LABELS,
            'poster_ids' => $ids,
            'poster_station_id' => $posterStation,
            'poster_category_id' => $posterCategory,
        ];
    });
    echo json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
