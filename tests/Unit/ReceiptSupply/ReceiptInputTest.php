<?php

declare(strict_types=1);

namespace Tests\Unit\ReceiptSupply;

use App\ReceiptSupply\PosterReceipt;
use App\ReceiptSupply\ReceiptInput;
use App\ReceiptSupply\TelegramReceiptSupply;
use App\Services\UserPermissionsService;
use PHPUnit\Framework\TestCase;

final class ReceiptInputTest extends TestCase
{
    public function testPaymentIsReadFromCaptionWithoutTreatingUnknownOrConflictingTextAsAnAccount(): void
    {
        self::assertSame('stas', ReceiptInput::payment('Оплачено: СС'));
        self::assertSame('stas', ReceiptInput::payment('счёт Стаса'));
        self::assertSame('vietnam', ReceiptInput::payment('РС, чек прилагаю'));
        self::assertSame('vietnam', ReceiptInput::payment('/supply@VerandamyBot РС'));
        self::assertSame('conflict', ReceiptInput::payment('СС или РС'));
        self::assertSame('', ReceiptInput::payment('фото кассы'));
    }

    public function testOnlyKnownConversionsAreAllowed(): void
    {
        self::assertSame(0.001, PosterReceipt::quantityFactor('гр.', 'kg'));
        self::assertSame(0.001, PosterReceipt::quantityFactor('ml', 'l'));
        self::assertNull(PosterReceipt::quantityFactor('коробка', 'p'));
        self::assertNull(PosterReceipt::quantityFactor('l', 'kg'));
    }

    public function testPermissionIsExplicitAndIndependentOfAdmin(): void
    {
        self::assertFalse(UserPermissionsService::effective('{"admin":1}')[TelegramReceiptSupply::PERMISSION]);
        self::assertTrue(UserPermissionsService::effective('{"telegram_supply":1}')[TelegramReceiptSupply::PERMISSION]);
        self::assertFalse(UserPermissionsService::effective('{"telegram_supply":"0"}')[TelegramReceiptSupply::PERMISSION]);
    }
}
