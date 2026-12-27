<?php

declare(strict_types=1);

namespace Tests\Unit\ReceiptSupply;

use App\Infrastructure\AiBrokerClient;
use App\Payday3\Services\PosterApiProvider;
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

    public function testReceiptPromptAndSchemaKeepUncertainFieldsHonest(): void
    {
        $prompt = ReceiptInput::recognitionPrompt();
        foreach (['currency=VND', 'суммы согласуются', 'без конвертации', 'adjustment=0',
            'date — пустая строка', 'Не подставляй текущую дату', 'Нечитаемая дата сама по себе',
            'kind=unclear', 'null',
            'kg, g, l, ml, pcs', 'gói, bó', 'не считай их штуками'] as $rule) {
            self::assertStringContainsString($rule, $prompt);
        }
        self::assertStringNotContainsString('-1', $prompt);
        $schema = ReceiptInput::recognitionSchema();
        $properties = $schema['properties'];
        $line = $properties['lines']['items']['properties'];
        self::assertSame(['integer', 'null'], $properties['total']['type']);
        self::assertSame(['integer', 'null'], $properties['adjustment']['type']);
        self::assertSame(['number', 'null'], $line['quantity']['type']);
        self::assertSame(['integer', 'null'], $line['amount']['type']);
        self::assertSame(['integer', 'null'], $line['unit_price']['type']);
        self::assertSame(['integer', 'null'], $line['discount']['type']);
        self::assertContains('unclear', $line['kind']['enum']);
        self::assertContains('unclear', $properties['kind']['enum']);
        self::assertFalse($schema['additionalProperties']);
        self::assertFalse($properties['lines']['items']['additionalProperties']);
    }

    public function testMissingDateAsksForManualReviewBeforeAnyPosterAccess(): void
    {
        $poster = new PosterReceipt(new PosterApiProvider(''), new AiBrokerClient('', ''));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Дата чека не читается. Укажите дату чека для ручной проверки.');
        $poster->prepare(['date' => '', 'currency' => 'VND', 'adjustment' => 0, 'total' => 1000, 'lines' => [
            ['kind' => 'food', 'quantity' => 1, 'amount' => 1000],
        ]], 'stas', '2026-12-28');
    }

    public function testUnknownAmountCannotReachPoster(): void
    {
        $poster = new PosterReceipt(new PosterApiProvider(''), new AiBrokerClient('', ''));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('В чеке есть строка с неизвестным товаром, количеством или суммой.');
        $poster->prepare(['date' => '2026-12-28', 'currency' => 'VND', 'adjustment' => 0, 'total' => 1000, 'lines' => [
            ['kind' => 'unclear', 'quantity' => null, 'amount' => null],
        ]], 'stas', '2026-12-28');
    }

    public function testUnknownAdjustmentAndExplicitOtherCurrencyRemainForManualReview(): void
    {
        $poster = new PosterReceipt(new PosterApiProvider(''), new AiBrokerClient('', ''));
        $receipt = ['date' => '2026-12-28', 'currency' => 'VND', 'adjustment' => 0, 'total' => 1000, 'lines' => [
            ['kind' => 'food', 'quantity' => 1, 'amount' => 1000],
        ]];
        foreach ([['adjustment' => null], ['currency' => 'USD'], ['date' => '2026-12-27']] as $change) {
            try {
                $poster->prepare(array_replace($receipt, $change), 'stas', '2026-12-28');
                self::fail('Uncertain receipt reached the Poster client.');
            } catch (\DomainException $e) {
                self::assertSame('Проверьте дату, валюту, скидки и итог чека.', $e->getMessage());
            }
        }
    }

    public function testPermissionIsExplicitAndIndependentOfAdmin(): void
    {
        self::assertFalse(UserPermissionsService::effective('{"admin":1}')[TelegramReceiptSupply::PERMISSION]);
        self::assertTrue(UserPermissionsService::effective('{"telegram_supply":1}')[TelegramReceiptSupply::PERMISSION]);
        self::assertFalse(UserPermissionsService::effective('{"telegram_supply":"0"}')[TelegramReceiptSupply::PERMISSION]);
    }
}
