<?php
declare(strict_types=1);

namespace SkyRoute\Pdf;

/**
 * Minimal PDF 1.4 writer with the standard Helvetica fonts. No external dependencies, so it runs on any PHP host.
 * Supports text, filled and outlined rectangles, lines, and multiple pages. Text is limited to printable ASCII;
 * other characters are transliterated or replaced, because the standard fonts do not include them.
 */
final class SimplePdf
{
    public const PAGE_W = 595.28;   // A4 width in points
    public const PAGE_H = 841.89;   // A4 height in points

    /** @var string[] completed page content streams */
    private array $pages = [];
    private string $content = '';
    private bool $open = false;

    public function __construct(private readonly string $title)
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        if ($this->open) {
            $this->pages[] = $this->content;
        }
        $this->content = '';
        $this->open = true;
    }

    public function text(float $x, float $y, string $text, int $size = 10, bool $bold = false, array $rgb = [30, 41, 59]): void
    {
        $this->content .= sprintf(
            "BT /%s %d Tf %s rg %.2f %.2f Td (%s) Tj ET\n",
            $bold ? 'F2' : 'F1',
            $size,
            $this->color($rgb),
            $x,
            $y,
            $this->escape($this->ascii($text))
        );
    }

    public function rect(float $x, float $y, float $w, float $h, array $fill): void
    {
        $this->content .= sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $this->color($fill), $x, $y, $w, $h);
    }

    public function outline(float $x, float $y, float $w, float $h, array $rgb = [203, 213, 225], float $width = 0.6): void
    {
        $this->content .= sprintf("%s RG %.2f w %.2f %.2f %.2f %.2f re S\n", $this->color($rgb), $width, $x, $y, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [203, 213, 225], float $width = 0.6): void
    {
        $this->content .= sprintf("%s RG %.2f w %.2f %.2f m %.2f %.2f l S\n", $this->color($rgb), $width, $x1, $y1, $x2, $y2);
    }

    /** Splits text into lines of at most $width characters, breaking at spaces. */
    public static function wrap(string $text, int $width): array
    {
        return explode("\n", wordwrap(trim($text), $width, "\n", true));
    }

    public function output(): string
    {
        if ($this->open) {
            $this->pages[] = $this->content;
            $this->open = false;
        }

        $pageCount = count($this->pages);
        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = (6 + 2 * $i) . ' 0 R';
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), $pageCount),
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => sprintf('<< /Title (%s) /Producer (SkyRoute demo) /Creator (SkyRoute) >>', $this->escape($this->ascii($this->title))),
        ];
        foreach ($this->pages as $i => $stream) {
            $pageId = 6 + 2 * $i;
            $contentId = $pageId + 1;
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_W,
                self::PAGE_H,
                $contentId
            );
            $objects[$contentId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($stream), $stream);
        }

        ksort($objects);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($out);
        $size = max(array_keys($objects)) + 1;
        $out .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $out .= "trailer\n<< /Size {$size} /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
        return $out;
    }

    private function color(array $rgb): string
    {
        return sprintf('%.3f %.3f %.3f', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    private function escape(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    private function ascii(string $s): string
    {
        $s = strtr($s, [
            '₹' => 'INR ', '–' => '-', '—' => '-', '’' => "'", '‘' => "'",
            '“' => '"', '”' => '"', '•' => '*', '·' => '-', '→' => '->', '✈' => '',
        ]);
        return preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '';
    }
}
