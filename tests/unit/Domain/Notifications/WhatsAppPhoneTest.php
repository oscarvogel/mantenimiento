<?php

declare(strict_types=1);

use App\Domain\Notifications\WhatsAppPhone;
use CodeIgniter\Test\CIUnitTestCase;

final class WhatsAppPhoneTest extends CIUnitTestCase
{
    public function testNormalizesSupportedInternationalPhone(): void
    {
        self::assertSame('5493764123456', WhatsAppPhone::normalize(' 5493764123456 '));
    }

    public function testEmptyPhoneIsOptional(): void
    {
        self::assertNull(WhatsAppPhone::normalize(''));
    }

    public function testRejectsArgentinePhoneWithoutMobileNine(): void
    {
        self::assertNull(WhatsAppPhone::normalize('543764123456'));
    }

    public function testRejectsTooShortPhone(): void
    {
        self::assertNull(WhatsAppPhone::normalize('12345'));
    }

    public function testNormalizesHumanFormattedArgentinePhone(): void
    {
        self::assertSame('5493755567158', WhatsAppPhone::normalize('+54 9 3755 56-7158'));
        self::assertSame('5493764123456', WhatsAppPhone::normalize('(+54) 9 3764.12.3456'));
        self::assertSame('5493764123456', WhatsAppPhone::normalize("+54\u{00A0}9\u{00A0}3764/12-3456"));
    }

    public function testFormattedPhoneStillRequiresTheArgentineMobileNine(): void
    {
        self::assertNull(WhatsAppPhone::normalize('+54 3764 12-3456'));
    }

    public function testRejectsFormattingWithLettersOrOnlySeparators(): void
    {
        self::assertNull(WhatsAppPhone::normalize('+54 9 3755 ABC'));
        self::assertNull(WhatsAppPhone::normalize(''));
        self::assertNull(WhatsAppPhone::normalize('+'));
        self::assertNull(WhatsAppPhone::normalize('- -'));
    }
}
