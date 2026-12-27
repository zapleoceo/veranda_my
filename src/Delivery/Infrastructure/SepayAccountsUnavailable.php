<?php

declare(strict_types=1);

namespace App\Delivery\Infrastructure;

/** Why the SePay account list could not be read; the message is shown in the admin. */
final class SepayAccountsUnavailable extends \RuntimeException
{
    public static function noToken(): self
    {
        return new self('На сервере не задан SEPAY_API_TOKEN.');
    }

    public static function noAnswer(): self
    {
        return new self('SePay не ответил или отклонил запрос. Обновите страницу чуть позже.');
    }
}
