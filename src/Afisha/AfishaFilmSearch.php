<?php

declare(strict_types=1);

namespace App\Afisha;

/** Search and rank only. Report links point to release pages, not to downloads. */
final class AfishaFilmSearch
{
    public const MAX_BYTES = 3_000_000_000;
    private const SEARCH = 'https://jac.red/api/v2.0/indexers/all/results';
    private const TRACKER_HOSTS = [
        'rutracker.org', 'www.rutracker.org', 'bitru.org', 'www.bitru.org',
        'rutor.info', 'www.rutor.info', 'rutor.org', 'nnmclub.to', 'www.nnmclub.to',
        'kinozal.tv', 'kinozal.me', 'megapeer.vip', 'megapeer.ru', 'selezen.org',
    ];

    /** Extract explicit title/year pairs from the already-validated AI plan. */
    public static function films(array $days): array
    {
        $films = [];
        foreach ([1, 2, 3, 4, 5, 6, 0] as $day) {
            $card = $days[$day] ?? [];
            if (($card['type'] ?? '') !== 'film') {
                continue;
            }
            foreach (($card['ru']['sessions'] ?? []) as $i => $session) {
                if (!preg_match('/«([^»]{1,100})»\s*\(((?:18|19|20)\d{2})\)/u', $session['text'] ?? '', $m)) {
                    continue;
                }
                $title = trim($m[1]);
                $year = (int) $m[2];
                $key = self::normalize($title) . '|' . $year;
                if ($title === '' || isset($films[$key])) {
                    continue;
                }
                $en = $card['en']['sessions'][$i] ?? [];
                $alias = '';
                if (($en['time'] ?? null) === ($session['time'] ?? null)
                    && preg_match('/[«“"]([^»”"]{1,100})[»”"]\s*\(' . $year . '\)/u', $en['text'] ?? '', $em)) {
                    $alias = trim($em[1]);
                }
                $films[$key] = ['title' => $title, 'year' => $year, 'alias' => $alias];
            }
        }

        return array_values($films);
    }

    public static function best(array $rows, array $film): ?array
    {
        $best = null;
        $names = array_filter(array_unique(array_map(self::normalize(...), [$film['title'], $film['alias']])));
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['Title'] ?? null) || !is_string($row['Details'] ?? null)
                || !is_int($row['Size'] ?? null) || $row['Size'] < 1 || $row['Size'] > self::MAX_BYTES
                || !is_int($row['Seeders'] ?? null) || $row['Seeders'] < 1
                || !self::safeLink($row['Details']) || !self::russianAudio($row['ffprobe'] ?? null)) {
                continue;
            }
            $label = self::normalize($row['Title']);
            if (!str_contains(' ' . $label . ' ', ' ' . $film['year'] . ' ')) {
                continue;
            }
            // Release titles begin with the original or local title, not a free-text mention.
            if (!array_filter($names, static fn ($name) => str_starts_with($label . ' ', $name . ' '))) {
                continue;
            }
            if ($best === null || $row['Seeders'] > $best['Seeders']
                || ($row['Seeders'] === $best['Seeders'] && $row['Size'] > $best['Size'])
                || ($row['Seeders'] === $best['Seeders'] && $row['Size'] === $best['Size'] && strcmp($row['Details'], $best['Details']) < 0)) {
                $best = $row;
            }
        }
        return $best;
    }

    /** @param callable(string):array|null $search */
    public static function report(array $days, ?callable $search = null, ?callable $diagnostic = null): string
    {
        $films = self::films($days);
        if ($films === []) {
            return '';
        }
        $deadline = microtime(true) + 30;
        $search ??= static function (string $query) use ($deadline): array {
            $milliseconds = (int) (($deadline - microtime(true)) * 1000);
            if ($milliseconds < 100) {
                throw new \RuntimeException('Лимит времени поиска');
            }
            return self::fetch($query, min(4000, $milliseconds));
        };
        $out = ['🎬 <b>Киноафиша · подборка</b>'];
        foreach ($films as $film) {
            $title = self::escape($film['title']) . ' (' . $film['year'] . ')';
            try {
                $primary = $film['alias'] ?: $film['title'];
                $rows = $search($primary . ' ' . $film['year']);
                $best = self::best($rows, $film);
                if ($diagnostic !== null) $diagnostic($film['title'] . ': ' . count($rows) . ' результатов');
                if ($best === null && self::normalize($primary) !== self::normalize($film['title'])) {
                    $rows = $search($film['title'] . ' ' . $film['year']);
                    $best = self::best($rows, $film);
                    if ($diagnostic !== null) $diagnostic($film['title'] . ': ' . count($rows) . ' результатов по русскому названию');
                }
            } catch (\Throwable $e) {
                $detail = $e instanceof \RuntimeException
                    && preg_match('/^(HTTP|cURL) [0-9]+$/D', $e->getMessage()) ? $e->getMessage() : 'ошибка ответа';
                if ($diagnostic !== null) $diagnostic($film['title'] . ': ' . $detail);
                $out[] = $title . ': поиск недоступен';
                continue;
            }
            if ($best === null) {
                $out[] = $title . ': нет варианта до 3 ГБ с отмеченной русской дорожкой';
                continue;
            }
            $out[] = '<a href="' . self::escape($best['Details']) . '">' . $title . '</a>'
                . ' · ' . number_format($best['Size'] / 1e9, 2, ',', '') . ' ГБ'
                . ' · ' . $best['Seeders'] . ' раздают · русская дорожка';
        }
        return implode("\n", $out);
    }

    private static function russianAudio(mixed $streams): bool
    {
        if (!is_array($streams)) {
            return false;
        }
        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['codec_type'] ?? '') === 'audio'
                && is_array($stream['tags'] ?? null)) {
                $language = array_change_key_case($stream['tags'])['language'] ?? '';
                if (is_string($language) && in_array(strtolower(trim($language)), ['ru', 'rus'], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function safeLink(string $url): bool
    {
        if (strlen($url) > 300 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        return ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])
            && in_array(strtolower($parts['host'] ?? ''), self::TRACKER_HOSTS, true);
    }

    private static function normalize(string $value): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace('ё', 'е', mb_strtolower($value))) ?? '');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function fetch(string $query, int $timeoutMs): array
    {
        $url = self::SEARCH . '?' . http_build_query(['Query' => $query, 'format' => 'json'], '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 4_000_000) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($ok === false) {
            throw new \RuntimeException('cURL ' . $errno);
        }
        if ($status !== 200) {
            throw new \RuntimeException('HTTP ' . $status);
        }
        $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $rows = is_array($data) ? ($data['Results'] ?? $data) : null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \RuntimeException('Неверный ответ поставщика поиска');
        }
        return $rows;
    }
}
