<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

use SkyRoute\Pdf\SimplePdf;
use SkyRoute\Services\DestinationService;

final class PgArrayAndPdfTest extends TestCase
{
    public function testPostgresArrayParsing(): void
    {
        $this->assertSame(['beaches', 'food'], DestinationService::pgArray('{beaches,food}'));
        $this->assertSame([], DestinationService::pgArray('{}'));
        $this->assertSame([], DestinationService::pgArray(null));
    }

    public function testPdfStructureAndCrossReferenceOffsetsAreCorrect(): void
    {
        $pdf = new SimplePdf('Test');
        $pdf->text(40, 800, 'Hello (world)', 12, true);
        $pdf->addPage();
        $pdf->text(40, 800, 'Page two', 10);
        $out = $pdf->output();

        $this->assertTrue(str_starts_with($out, '%PDF-1.4'));
        $this->assertTrue(str_contains($out, '/Count 2'));
        $this->assertTrue(str_ends_with(rtrim($out), '%%EOF'));

        preg_match('/startxref\s+(\d+)/', $out, $m);
        $xref = (int) $m[1];
        $this->assertTrue(substr($out, $xref, 4) === 'xref', 'startxref must point at the xref table');

        preg_match_all('/(\d{10}) 00000 n/', $out, $entries);
        $this->assertTrue(count($entries[1]) >= 7, 'expected entries for every object');
        foreach ($entries[1] as $i => $offset) {
            $id = $i + 1;
            $this->assertSame("{$id} 0 obj", substr($out, (int) $offset, strlen("{$id} 0 obj")), "offset for object {$id}");
        }
    }

    public function testNonAsciiIsTransliterated(): void
    {
        $pdf = new SimplePdf('Money');
        $pdf->text(40, 700, '₹ 5', 10);
        $this->assertTrue(str_contains($pdf->output(), '(INR 5)'));
    }
}
