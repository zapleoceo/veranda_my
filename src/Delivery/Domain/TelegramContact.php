<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * The guest's Telegram as staff read it in Poster: one line in the client
 * card's comment and in every Mini App order's comment.
 *
 *   «Telegram: @dima · id 169510539»  (no username → the name instead)
 *
 * The card's comment is shared with other modules (influencers keep their
 * «Имя | cb=7 | s=ig:@x» block there), so the line is written only into an
 * empty comment or over our own earlier line — never over anything else.
 */
final class TelegramContact
{
    public const PREFIX = 'Telegram: ';

    public static function line(TelegramUser $u): string
    {
        $who = $u->username !== '' ? '@' . ltrim($u->username, '@') : trim($u->displayName());
        return self::PREFIX . $who . ' · id ' . $u->id;
    }

    /** The comment to save, or null to leave the card alone. */
    public static function forCard(string $current, TelegramUser $u): ?string
    {
        $line = self::line($u);
        $current = trim($current);
        if ($current === $line) return null;
        if ($current === '' || str_starts_with($current, self::PREFIX)) return $line;
        return null; // someone else's comment (influencer block, staff notes)
    }
}
