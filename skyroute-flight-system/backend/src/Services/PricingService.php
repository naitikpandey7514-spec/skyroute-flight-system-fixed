<?php
declare(strict_types=1);

namespace SkyRoute\Services;

/**
 * Server-side fare calculation. Money is handled as integer paise (1/100 rupee) to avoid
 * floating-point rounding errors. The browser never supplies or overrides these amounts.
 *
 * Demo rules: children pay the adult fare; infants (no seat) pay 10% of the base fare and no taxes.
 */
final class PricingService
{
    public const INFANT_BASE_PERCENT = 10;

    public static function toPaise(float|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromPaise(int $paise): float
    {
        return round($paise / 100, 2);
    }

    /**
     * @return array{currency:string, lines:array, base_total:float, taxes_total:float, total:float}
     */
    public static function breakdown(int $basePaise, int $taxPaise, int $adults, int $children, int $infants): array
    {
        $infantBase = intdiv($basePaise * self::INFANT_BASE_PERCENT, 100);

        $groups = [
            ['Adult (12+ years)', $adults, $basePaise, $taxPaise],
            ['Child (2 to 11 years)', $children, $basePaise, $taxPaise],
            ['Infant (under 2, no seat)', $infants, $infantBase, 0],
        ];

        $lines = [];
        $baseTotal = 0;
        $taxTotal = 0;
        foreach ($groups as [$label, $qty, $unitBase, $unitTax]) {
            if ($qty <= 0) {
                continue;
            }
            $lineBase = $qty * $unitBase;
            $lineTax = $qty * $unitTax;
            $baseTotal += $lineBase;
            $taxTotal += $lineTax;
            $lines[] = [
                'label' => $label,
                'quantity' => $qty,
                'unit_base' => self::fromPaise($unitBase),
                'unit_taxes' => self::fromPaise($unitTax),
                'line_total' => self::fromPaise($lineBase + $lineTax),
            ];
        }

        return [
            'currency' => 'INR',
            'lines' => $lines,
            'base_total' => self::fromPaise($baseTotal),
            'taxes_total' => self::fromPaise($taxTotal),
            'total' => self::fromPaise($baseTotal + $taxTotal),
        ];
    }
}
