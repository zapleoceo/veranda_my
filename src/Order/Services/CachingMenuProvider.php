<?php

declare(strict_types=1);

namespace App\Order\Services;

use App\Order\Contracts\PosterMenuProviderInterface;

/**
 * Decorator: keeps the live Poster menu for a few minutes in a private file
 * so a busy public page doesn't call menu.getProducts on every open.
 *
 * On a Poster failure a stale copy (up to a day old) is served instead of
 * an error — guests can still browse. Use it for browsing only: checkout
 * must price against the uncached provider.
 */
final class CachingMenuProvider implements PosterMenuProviderInterface
{
    private const STALE_TTL = 86400;

    public function __construct(
        private readonly PosterMenuProviderInterface $inner,
        private readonly string                      $dir,
        private readonly int                         $ttlSeconds = 300,
    ) {}

    public function fetchCategories(): array
    {
        return $this->remember('categories', fn() => $this->inner->fetchCategories());
    }

    public function fetchActiveProducts(): array
    {
        return $this->remember('products', fn() => $this->inner->fetchActiveProducts());
    }

    public function invalidateProducts(): void
    {
        @unlink($this->path('products'));
    }

    private function path(string $key): string
    {
        return rtrim($this->dir, '/\\') . '/menu_' . $key . '.ser';
    }

    private function remember(string $key, callable $load): array
    {
        $file = $this->path($key);
        $age  = is_file($file) ? time() - (int)filemtime($file) : PHP_INT_MAX;

        if ($age < $this->ttlSeconds && ($cached = $this->read($file)) !== null) {
            return $cached;
        }
        try {
            $fresh = $load();
        } catch (\Throwable $e) {
            if ($age < self::STALE_TTL && ($cached = $this->read($file)) !== null) {
                return $cached;
            }
            throw $e;
        }
        if ($fresh) {
            @file_put_contents($file, serialize($fresh), LOCK_EX);
        }
        return $fresh;
    }

    private function read(string $file): ?array
    {
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') return null;
        $data = @unserialize($raw, ['allowed_classes' => [
            \App\Order\Domain\Category::class,
            \App\Order\Domain\MenuItem::class,
            \App\Order\Domain\ModifierGroup::class,
            \App\Order\Domain\ModifierOption::class,
            \App\Order\Domain\ModificationAddOn::class,
        ]]);
        return is_array($data) ? $data : null;
    }
}
