<?php

declare(strict_types=1);

namespace App\Delivery\Domain;

/**
 * The Telegram account behind a Mini App request, taken from a
 * signature-checked initData `user` field — never from client JSON.
 */
final class TelegramUser
{
    public function __construct(
        public readonly int    $id,
        public readonly string $firstName,
        public readonly string $lastName = '',
        public readonly string $username = '',
        public readonly string $languageCode = '',
    ) {
        if ($id <= 0) {
            throw new \InvalidArgumentException('telegram_user_invalid');
        }
    }

    /** @param array<string,mixed> $u decoded initData.user */
    public static function fromArray(array $u): self
    {
        return new self(
            id:           (int)($u['id'] ?? 0),
            firstName:    trim((string)($u['first_name'] ?? '')),
            lastName:     trim((string)($u['last_name'] ?? '')),
            username:     trim((string)($u['username'] ?? '')),
            languageCode: strtolower(trim((string)($u['language_code'] ?? ''))),
        );
    }

    public function displayName(): string
    {
        $name = trim($this->firstName . ' ' . $this->lastName);
        return $name !== '' ? $name : ($this->username !== '' ? $this->username : 'Гость');
    }
}
