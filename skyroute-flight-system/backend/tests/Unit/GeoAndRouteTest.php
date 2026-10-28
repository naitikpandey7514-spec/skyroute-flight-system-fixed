<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

use SkyRoute\Services\Geo;

final class GeoAndRouteTest extends TestCase
{
    public function testDelhiToMumbaiIsAboutOneThousandOneHundredKm(): void
    {
        $km = Geo::distanceKm(28.5562, 77.1000, 19.0896, 72.8656);
        $this->assertTrue($km > 1100 && $km < 1200, "distance was {$km}");
    }

    public function testSamePointIsZero(): void
    {
        $this->assertNear(0.0, Geo::distanceKm(10.0, 10.0, 10.0, 10.0), 0.0001);
    }
}
