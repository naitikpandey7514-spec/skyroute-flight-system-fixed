<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

use SkyRoute\Services\PricingService;

final class PricingServiceTest extends TestCase
{
    public function testFamilyBreakdownTotal(): void
    {
        // Base 1000 and tax 200 per adult. Two adults, one child at the adult fare, one infant at 10% base with no tax.
        $b = PricingService::breakdown(100000, 20000, 2, 1, 1);
        $this->assertNear(3700.0, $b['total'], 0.001);
        $this->assertNear(3700.0 - 2 * 200 - 200 - 0, $b['base_total'], 0.001);
    }

    public function testInfantPaysTenPercentBaseAndNoTax(): void
    {
        $b = PricingService::breakdown(100000, 20000, 1, 0, 1);
        $infant = $b['lines'][1];
        $this->assertSame('Infant (under 2, no seat)', $infant['label']);
        $this->assertNear(100.0, $infant['line_total'], 0.001);
    }

    public function testToPaiseRoundsWithoutFloatDrift(): void
    {
        $this->assertSame(1999, PricingService::toPaise(19.99));
        $this->assertSame(10, PricingService::toPaise('0.10'));
    }

    public function testFromPaiseReturnsTwoDecimals(): void
    {
        $this->assertNear(12.35, PricingService::fromPaise(1235), 0.0001);
    }
}
