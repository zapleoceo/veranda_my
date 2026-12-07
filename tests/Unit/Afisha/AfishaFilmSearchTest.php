<?php

declare(strict_types=1);

namespace Tests\Unit\Afisha;

use App\Afisha\AfishaFilmSearch;
use PHPUnit\Framework\TestCase;

final class AfishaFilmSearchTest extends TestCase
{
    public function testExtractsAndDeduplicatesOnlyNamedMovies(): void
    {
        $card = $this->card();
        self::assertSame(
            [['title' => 'Феи', 'year' => 2008, 'alias' => 'Tinker Bell']],
            AfishaFilmSearch::films([2 => $card, 4 => $card, 5 => array_replace($card, ['type' => 'music'])])
        );
    }

    public function testFiltersAndRanksBySeedersWithInclusiveCap(): void
    {
        $top = array_replace($this->row(), ['Seeders' => 15, 'Size' => 3_000_000_000]);
        $rows = [
            $this->row(), $top,
            array_replace($top, ['Seeders' => 200, 'Size' => 3_000_000_001]),
            array_replace($top, ['Seeders' => 199, 'Title' => 'Феи (2014)']),
            array_replace($top, ['Seeders' => 198, 'Title' => 'Иное: Феи (2008)']),
            array_replace($top, ['Seeders' => 197, 'Details' => 'https://rutracker.org.evil.test/file']),
            array_replace($top, ['Seeders' => 196, 'ffprobe' => [['codec_type' => 'subtitle', 'tags' => ['language' => 'rus']]]]),
        ];
        self::assertSame($top, AfishaFilmSearch::best($rows, AfishaFilmSearch::films([2 => $this->card()])[0]));
    }

    public function testOneReportWithLinkAndFailureWithoutSideEffects(): void
    {
        $calls = [];
        $card = $this->card();
        $card['ru']['sessions'][] = ['time' => '20:00', 'text' => '«Динозавр» (2000)'];
        $report = AfishaFilmSearch::report([2 => $card], function ($query) use (&$calls): array {
            $calls[] = $query;
            if (count($calls) === 2) {
                throw new \RuntimeException('temporary provider outage');
            }
            return [$this->row(), $this->row()];
        });
        self::assertSame(['Tinker Bell 2008', 'Динозавр 2000'], $calls);
        self::assertStringContainsString('<a href="https://rutracker.org/forum/viewtopic.php?t=42">Феи (2008)</a>', $report);
        self::assertStringContainsString('Динозавр (2000): поиск недоступен', $report);
        self::assertSame(1, substr_count($report, '<a '));
        self::assertSame('', AfishaFilmSearch::report([], static fn () => throw new \RuntimeException('unexpected lookup')));
    }

    private function row(): array
    {
        return [
            'Title' => 'Tinker Bell (2008) WEB-DL', 'Seeders' => 12, 'Size' => 2_000_000_000,
            'Details' => 'https://rutracker.org/forum/viewtopic.php?t=42',
            'ffprobe' => [['codec_type' => 'audio', 'tags' => ['LANGUAGE' => 'RUS']]],
        ];
    }

    private function card(): array
    {
        return [
            'type' => 'film',
            'ru' => ['sessions' => [['time' => '18:00', 'text' => '«Феи» (2008), детский сеанс']]],
            'en' => ['sessions' => [['time' => '18:00', 'text' => '“Tinker Bell” (2008)']]],
        ];
    }
}
