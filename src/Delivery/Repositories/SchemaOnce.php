<?php

declare(strict_types=1);

namespace App\Delivery\Repositories;

use App\Infrastructure\Config;

/**
 * Runs a repository's CREATE/ALTER only when its code changed, not on every
 * request: PHP-FPM forgets static flags between requests, so the done-mark
 * is a file named after the table and the repository file's mtime (a deploy
 * that edits the schema code makes a new mark and the DDL runs once more).
 */
final class SchemaOnce
{
    public static function ensure(string $table, string $repoFile, callable $ddl): void
    {
        $mark = self::markFile($table, $repoFile);
        if ($mark !== null && is_file($mark)) return;
        $ddl();
        if ($mark !== null) @file_put_contents($mark, date('c'));
    }

    private static function markFile(string $table, string $repoFile): ?string
    {
        try {
            $dir = Config::privateDir('cache');
        } catch (\Throwable) {
            return null;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return null;
        $tag = preg_replace('/\W+/', '_', $table) . '_' . (int)@filemtime($repoFile);
        return $dir . '/schema_' . $tag . '.ok';
    }
}
