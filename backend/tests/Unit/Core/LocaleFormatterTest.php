<?php

namespace Tests\Unit\Core;

use App\Modules\Core\Support\LocaleFormatter;
use DateTimeImmutable;
use Tests\TestCase;

class LocaleFormatterTest extends TestCase
{
    public function test_numbers(): void
    {
        $this->assertSame('1 234,5', (new LocaleFormatter('fr'))->number(1234.5));
        $this->assertSame('1,234.5', (new LocaleFormatter('en'))->number(1234.5));
    }

    public function test_money_in_usd_and_cdf(): void
    {
        $this->assertSame('1 500,00 $US', (new LocaleFormatter('fr'))->money(1500, 'USD'));
        $this->assertSame('US$1,500.00', (new LocaleFormatter('en'))->money(1500, 'USD'));
        $this->assertStringContainsString('FC', (new LocaleFormatter('fr'))->money(1500, 'CDF'));
    }

    public function test_dates_use_the_site_timezone(): void
    {
        $utc = new DateTimeImmutable('2026-11-19T23:30:00Z');
        $this->assertSame('20/11/2026 00:30', (new LocaleFormatter('fr'))->date($utc, true));
        $this->assertSame('19/11/2026', (new LocaleFormatter('en'))->date($utc, false, 'UTC'));
    }
}
