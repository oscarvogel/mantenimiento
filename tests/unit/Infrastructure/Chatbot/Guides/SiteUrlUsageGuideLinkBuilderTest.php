<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Chatbot\Guides;

use App\Infrastructure\Chatbot\Guides\SiteUrlUsageGuideLinkBuilder;
use PHPUnit\Framework\TestCase;

final class SiteUrlUsageGuideLinkBuilderTest extends TestCase
{
    public function testBuildsUrlWithSiteUrlAndDoesNotHardcodeDomain(): void
    {
        $builder = new SiteUrlUsageGuideLinkBuilder();

        self::assertSame(site_url('viajes/operativos/nuevo'), $builder->build('viajes/operativos/nuevo'));
        self::assertSame(site_url('viajes/operativos'), $builder->build('/viajes/operativos'));
        self::assertStringStartsWith(rtrim(base_url(), '/') . '/', $builder->build('viajes/operativos'));
    }
}
