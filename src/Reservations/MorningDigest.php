<?php

declare(strict_types=1);

namespace App\Reservations;

/**
 * The 10:00 staff message (format approved by the owner, 2026-12-06):
 *
 *   ☀️ Доброе утро, команда!
 *   6 декабря, суббота
 *
 *   📅 Брони с сайта: 3 (12 гостей)
 *   • 13:00 — 2 гостя, Терраса, стол 4
 *   • 19:00 — 6 гостей, стол 21 — день рождения
 *
 *   🎬 Вечером кино: «Дюна», 19:30        (only on a film day)
 *   🚫 На стопе: свиной шашлык (до 14:00) (only when something is stopped)
 *
 * Bookings carry time, guests, hall/table and the guest's comment with phone
 * numbers, @handles and links taken out — no names or phones.
 */
final class MorningDigest
{
    private const MONTHS = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    private const DAYS = ['воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'];

    /**
     * @param list<array{time:string,guests:int,id?:int,qr_code?:string,tg_message_id?:int,hall?:string,table?:string,comment?:string}> $bookings
     * @param list<array{time:string,text:string}> $films today's film sessions
     * @param list<array{dish_name:string,mode:string,until_ts:int|string}> $stops
     * @param bool $bookingsKnown false when the database could not be read
     */
    public static function build(\DateTimeImmutable $today, array $bookings, array $films, array $stops, bool $bookingsKnown = true, string $chatId = ''): string
    {
        $lines = [
            '☀️ <b>Доброе утро, команда!</b>',
            (int)$today->format('j') . ' ' . self::MONTHS[(int)$today->format('n')] . ', ' . self::DAYS[(int)$today->format('w')],
            '',
        ];

        if (!$bookingsKnown) {
            $lines[] = '📅 Брони с сайта: не удалось проверить';
        } elseif ($bookings === []) {
            $lines[] = '📅 Брони с сайта: на сегодня нет';
        } else {
            $guests = array_sum(array_map(static fn(array $b) => (int)$b['guests'], $bookings));
            $lines[] = '📅 Брони с сайта: ' . count($bookings) . ' (' . self::guests($guests) . ')';
            foreach ($bookings as $b) {
                $where = trim(implode(', ', array_filter([
                    trim((string)($b['hall'] ?? '')),
                    trim((string)($b['table'] ?? '')) !== '' ? 'стол ' . trim((string)$b['table']) : '',
                ])));
                $comment = self::cleanComment((string)($b['comment'] ?? ''));
                $lines[] = '• ' . self::bookingCode($b, $chatId) . self::esc($b['time']) . ' — ' . self::guests((int)$b['guests'])
                    . ($where !== '' ? ', ' . self::esc($where) : '')
                    . ($comment !== '' ? ' — ' . self::esc($comment) : '');
            }
        }

        $extra = [];
        $films = array_values(array_filter($films, static fn(array $f) => trim((string)$f['text']) !== '' || trim((string)$f['time']) !== ''));
        if ($films !== []) {
            $extra[] = '🎬 Вечером кино: ' . implode('; ', array_map(static fn(array $f) => trim(
                (trim((string)$f['text']) !== '' ? '«' . self::esc(trim((string)$f['text'])) . '»' : '')
                . (trim((string)$f['time']) !== '' ? ', ' . self::esc(trim((string)$f['time'])) : ''), ', '), $films));
        }
        if ($stops !== []) {
            $tz = $today->getTimezone();
            $extra[] = '🚫 На стопе: ' . implode(', ', array_map(static function (array $s) use ($tz, $today): string {
                $until = (new \DateTimeImmutable('@' . (int)$s['until_ts']))->setTimezone($tz);
                $at = $until->format('Y-m-d') === $today->format('Y-m-d') ? $until->format('H:i') : $until->format('d.m H:i');
                $name = mb_strtolower(mb_substr((string)$s['dish_name'], 0, 1)) . mb_substr((string)$s['dish_name'], 1);
                return self::esc($name) . ' (' . (($s['mode'] ?? '') === 'courier' ? 'не доставляем ' : '') . 'до ' . $at . ')';
            }, $stops));
        }
        if ($extra !== []) {
            $lines[] = '';
            array_push($lines, ...$extra);
        }

        return implode("\n", $lines);
    }

    private static function bookingCode(array $booking, string $chatId): string
    {
        $code = trim((string)($booking['qr_code'] ?? ''));
        if ($code === '') $code = (string)($booking['id'] ?? '');
        if ($code === '') return '';

        $label = self::esc($code);
        $messageId = (int)($booking['tg_message_id'] ?? 0);
        if ($messageId > 0 && preg_match('/^-100(\d+)$/D', trim($chatId), $m)) {
            return '<a href="https://t.me/c/' . $m[1] . '/' . $messageId . '">' . $label . '</a>, ';
        }
        return '<b>' . $label . '</b>, ';
    }

    /** 1 гость, 2 гостя, 5 гостей, 21 гость. */
    public static function guests(int $n): string
    {
        $mod10 = $n % 10;
        $mod100 = $n % 100;
        $word = ($mod10 === 1 && $mod100 !== 11) ? 'гость'
            : (($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) ? 'гостя' : 'гостей');
        return $n . ' ' . $word;
    }

    /** One line, no phones, @handles or links, at most 80 characters. */
    public static function cleanComment(string $s): string
    {
        $s = preg_replace('~https?://\S+|www\.\S+|t\.me/\S+~iu', '', $s) ?? '';
        $s = preg_replace('~@\w+~u', '', $s) ?? '';
        $s = preg_replace('~\+?\d[\d\s\-().]{6,}\d~u', '', $s) ?? '';
        $s = preg_replace('~\b(тг|tg|telegram|телеграм|whatsapp|ватсап|zalo|тел\.?|phone)\s*:?\s*(?=[,.;]|$)~iu', '', $s) ?? '';
        $s = trim(preg_replace('~\s+~u', ' ', $s) ?? '', " \t,.;:—-");
        return mb_strlen($s) > 80 ? rtrim(mb_substr($s, 0, 79)) . '…' : $s;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
