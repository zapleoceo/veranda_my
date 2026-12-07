<?php

declare(strict_types=1);

namespace Tests\Unit\Afisha;

use App\Afisha\AfishaUpdater;
use PHPUnit\Framework\TestCase;

/** 07.12: постер «Дискотека по бачате» с подписью в 20 символов прошёл мимо афиши. */
final class AfishaPosterTest extends TestCase
{
    public function testLargestPhotoSizeIsThePoster(): void
    {
        $msg = ['caption' => 'Сегодня в зоне сцены', 'photo' => [
            ['file_id' => 'small', 'width' => 90],
            ['file_id' => 'medium', 'width' => 320],
            ['file_id' => 'large', 'width' => 941],
        ]];
        self::assertSame('large', AfishaUpdater::posterFileId($msg));
    }

    public function testImageSentAsFileIsAPoster(): void
    {
        $msg = ['document' => ['file_id' => 'doc1', 'mime_type' => 'image/png']];
        self::assertSame('doc1', AfishaUpdater::posterFileId($msg));
    }

    public function testNonImageFileAndPlainTextHaveNoPoster(): void
    {
        self::assertSame('', AfishaUpdater::posterFileId(['document' => ['file_id' => 'd', 'mime_type' => 'application/pdf']]));
        self::assertSame('', AfishaUpdater::posterFileId(['text' => 'Афиша на неделю']));
    }
}
