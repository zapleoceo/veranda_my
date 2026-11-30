<?php

declare(strict_types=1);

namespace App\Delivery\Contracts;

/**
 * How the menu on the site (/links/menu) is laid out: sections (Кухня, Бар),
 * their categories with curated names in every language, and which Poster
 * products are published there, in the site's order. The Mini App shows
 * the same menu instead of the raw Poster categories.
 */
interface SiteMenuLayoutInterface
{
    /**
     * Ordered list; an empty list means «unknown» (the caller falls back).
     *
     * @return list<array{
     *   section_id:int, section:array{ru:string,en:string,vi:string},
     *   category_id:int, category:array{ru:string,en:string,vi:string},
     *   poster_ids:list<int>,
     *   titles:array<int, array{ru:string,en:string,vi:string}>
     * }>
     */
    public function layout(): array;
}
