<?php

declare(strict_types=1);

namespace App\Mcp\Services;

/**
 * Куда можно вернуть код входа: сам Claude или программа на том же компьютере
 * (Claude Code). Другого адреса у первых клиентов нет, а чужой сайт с похожим
 * именем кода не получит.
 */
final class RedirectUris
{
    private const CLAUDE   = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];
    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public static function acceptable(string $uri): bool
    {
        if (in_array($uri, self::CLAUDE, true)) return true;
        if (strlen($uri) > 300 || preg_match('/[\x00-\x20\x7F-\xFF\\\\]/', $uri)) return false;
        $p = parse_url($uri);
        if (!is_array($p) || empty($p['host']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) return false;
        return strtolower($p['scheme'] ?? '') === 'http' && self::isLoopback($p['host']);
    }

    /**
     * Точное совпадение с зарегистрированным; у локальной программы порт может
     * быть любым (RFC 8252 §7.3).
     *
     * @param list<string> $registered
     */
    public static function matches(string $uri, array $registered): bool
    {
        if (!self::acceptable($uri)) return false;
        foreach ($registered as $known) {
            if ($uri === $known || (self::isLoopback((string) parse_url($uri, PHP_URL_HOST))
                    && self::withoutPort($uri) === self::withoutPort((string) $known))) {
                return true;
            }
        }
        return false;
    }

    private static function isLoopback(string $host): bool
    {
        return in_array(strtolower($host), self::LOOPBACK, true);
    }

    private static function withoutPort(string $uri): string
    {
        $p = parse_url($uri) ?: [];
        return ($p['scheme'] ?? '') . '://' . ($p['host'] ?? '') . ($p['path'] ?? '') . '?' . ($p['query'] ?? '');
    }
}
