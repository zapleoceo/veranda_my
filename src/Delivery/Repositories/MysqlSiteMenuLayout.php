<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Delivery\Contracts\SiteMenuLayoutInterface;
use App\Infrastructure\Database;

/**
 * Reads the site menu layout from the tables /links/menu renders from
 * (menu_workshops → menu_categories → menu_items, with translations), with
 * the same filters: shown on site, published, active in Poster, named in
 * Russian. Translation tables use «vn» for Vietnamese.
 */
final class MysqlSiteMenuLayout implements SiteMenuLayoutInterface
{
    /** @param \Closure(): Database $db resolved on first use, so a missing DB only drops back to the Poster menu */
    public function __construct(private readonly \Closure $db) {}

    public function layout(): array
    {
        $db = ($this->db)();
        $pmi  = $db->t('poster_menu_items');
        $mw   = $db->t('menu_workshops');
        $mwTr = $db->t('menu_workshop_tr');
        $mc   = $db->t('menu_categories');
        $mcTr = $db->t('menu_category_tr');
        $mi   = $db->t('menu_items');
        $miTr = $db->t('menu_item_tr');

        $rows = $db->query(
            "SELECT w.id AS wid, c.id AS cid, p.poster_id,
                    wru.name AS w_ru, COALESCE(wen.name, '') AS w_en, COALESCE(wvn.name, '') AS w_vi,
                    cru.name AS c_ru, COALESCE(cen.name, '') AS c_en, COALESCE(cvn.name, '') AS c_vi,
                    COALESCE(NULLIF(iru.title, ''), p.name_raw, '') AS i_ru, COALESCE(ien.title, '') AS i_en, COALESCE(ivn.title, '') AS i_vi
             FROM {$mi} mi
             JOIN {$pmi} p ON p.id = mi.poster_item_id AND p.is_active = 1
             JOIN {$mc} c ON c.id = mi.category_id AND c.show_on_site = 1
             JOIN {$mw} w ON w.id = c.workshop_id AND w.show_on_site = 1
             JOIN {$mcTr} cru ON cru.category_id = c.id AND cru.lang = 'ru' AND cru.name <> ''
             JOIN {$mwTr} wru ON wru.workshop_id = w.id AND wru.lang = 'ru' AND wru.name <> ''
             LEFT JOIN {$mcTr} cen ON cen.category_id = c.id AND cen.lang = 'en'
             LEFT JOIN {$mcTr} cvn ON cvn.category_id = c.id AND cvn.lang = 'vn'
             LEFT JOIN {$mwTr} wen ON wen.workshop_id = w.id AND wen.lang = 'en'
             LEFT JOIN {$mwTr} wvn ON wvn.workshop_id = w.id AND wvn.lang = 'vn'
             LEFT JOIN {$miTr} iru ON iru.item_id = mi.id AND iru.lang = 'ru'
             LEFT JOIN {$miTr} ien ON ien.item_id = mi.id AND ien.lang = 'en'
             LEFT JOIN {$miTr} ivn ON ivn.item_id = mi.id AND ivn.lang = 'vn'
             WHERE mi.is_published = 1
             ORDER BY w.sort_order, wru.name, c.sort_order, cru.name, mi.sort_order, p.poster_id"
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $cid = (int)$r['cid'];
            if (!isset($out[$cid])) {
                $out[$cid] = [
                    'section_id'  => (int)$r['wid'],
                    'section'     => self::names($r, 'w'),
                    'category_id' => $cid,
                    'category'    => self::names($r, 'c'),
                    'poster_ids'  => [],
                    'titles'      => [],
                ];
            }
            $out[$cid]['poster_ids'][] = (int)$r['poster_id'];
            // The dish names the site shows (curated, translated), by Poster id.
            if (trim((string)$r['i_ru']) !== '') $out[$cid]['titles'][(int)$r['poster_id']] = self::names($r, 'i');
        }
        return array_values($out);
    }

    /** @return array{ru:string,en:string,vi:string} empty translations fall back to Russian */
    private static function names(array $r, string $p): array
    {
        $ru = trim((string)$r[$p . '_ru']);
        return [
            'ru' => $ru,
            'en' => trim((string)$r[$p . '_en']) ?: $ru,
            'vi' => trim((string)$r[$p . '_vi']) ?: $ru,
        ];
    }
}
