<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use RuntimeException;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Pdf\SimplePdf;
use SkyRoute\Services\PricingService;
use SkyRoute\Repositories\BookingRepository;

/**
 * Verification codes, public verification, and PDF e-tickets and receipts.
 * Documents are labelled as demo records. They are not airline-issued tickets.
 */
final class TicketService
{
    private const NAVY = [10, 26, 58];
    private const SKY = [186, 230, 253];
    private const INK = [15, 23, 42];
    private const GREY = [100, 116, 139];
    private const RED = [185, 28, 28];
    private const CABIN = [
        'economy' => 'Economy', 'premium_economy' => 'Premium Economy', 'business' => 'Business', 'first' => 'First Class',
    ];
    private const METHOD = [
        'upi' => 'UPI', 'debit_card' => 'Debit card', 'credit_card' => 'Credit card',
        'net_banking' => 'Net banking', 'wallet' => 'Wallet',
    ];

    /** Verification code: a 24-character HMAC of the booking reference. It reveals nothing about passengers. */
    public static function verificationToken(string $reference): string
    {
        $key = (string) Config::get('app_key', '');
        if (strlen($key) < 32) {
            throw new RuntimeException('APP_KEY must be set to at least 32 characters to issue verification codes.');
        }
        return substr(hash_hmac('sha256', 'verify|' . $reference, $key), 0, 24);
    }

    public static function verificationUrl(string $reference): string
    {
        return rtrim((string) Config::get('frontend_url'), '/') . '/verify/' . $reference . '/' . self::verificationToken($reference);
    }

    /** Public check for a booking reference and code. Returns only what a verifier needs; no passport data. */
    public static function verify(string $reference, string $token): array
    {
        $repo = new BookingRepository();
        $booking = $repo->findByReference($reference);
        if ($booking === null || !hash_equals(self::verificationToken($reference), $token)) {
            return ['valid' => false, 'message' => 'This booking could not be verified. Check the reference and code.'];
        }

        $legs = array_map(fn (array $l) => [
            'leg' => $l['leg'],
            'flight_number' => $l['airline_code'] . ' ' . $l['flight_number'],
            'route' => $l['origin_code'] . ' to ' . $l['dest_code'],
            'departure_local' => (new DateTimeImmutable($l['departure_at']))->setTimezone(new \DateTimeZone($l['origin_tz']))->format(DATE_ATOM),
        ], $repo->legs((int) $booking['id']));

        $passengers = array_map(fn (array $p) => self::maskName($p['full_name']), $repo->passengers((int) $booking['id']));
        $confirmed = $booking['status'] === 'CONFIRMED';

        return [
            'valid' => $confirmed,
            'reference' => $booking['booking_reference'],
            'status' => $booking['status'],
            'message' => $confirmed
                ? 'Booking confirmed in the SkyRoute demo system. This is not an airline check-in.'
                : 'This booking exists but is not confirmed.',
            'legs' => $legs,
            'passengers' => $passengers,
            'demo' => true,
        ];
    }

    /** Generates the e-ticket PDF for a confirmed booking (presented by BookingService::get). */
    public static function ticketPdf(array $b): string
    {
        $pdf = new SimplePdf('SkyRoute e-ticket ' . $b['reference']);
        $y = self::header($pdf, 'Electronic ticket and itinerary', $b['reference']);

        $pdf->rect(40, 700, 515, 26, [254, 226, 226]);
        $pdf->text(50, 708, 'DEMO - NOT VALID FOR AIR TRAVEL', 11, true, self::RED);
        $pdf->text(40, 682, 'Status: ' . self::statusLabel($b['status']) . '   |   Booked: '
            . self::date($b['created_at']) . '   |   ' . ($b['trip_type'] === 'roundtrip' ? 'Round trip' : 'One way'), 9, false, self::GREY);

        $y = 660;
        $flightNumbers = [];
        foreach ($b['legs'] as $leg) {
            $flightNumbers[$leg['flight_id']] = $leg['flight_number'];
            $y = self::legCard($pdf, $leg, $y);
        }

        $y = self::room($pdf, $y, 120) - 6;
        $pdf->text(40, $y, 'Travellers', 12, true, self::INK);
        $y -= 18;
        foreach ($b['passengers'] as $p) {
            $y = self::room($pdf, $y, 60);
            $pdf->text(40, $y, $p['full_name'], 10, true, self::INK);
            $pdf->text(250, $y, strtoupper($p['type']), 9, false, self::GREY);
            $pdf->text(330, $y, 'Ticket: ' . ($p['ticket_number'] ?? 'not issued'), 9, true, self::NAVY);
            $y -= 13;
            $seatText = array_map(fn (array $s) => ($flightNumbers[$s['flight_id']] ?? '') . ' seat ' . $s['seat_number'], $p['seats']);
            $pdf->text(40, $y, $seatText ? 'Seats: ' . implode('; ', $seatText) : 'No seat (infant on lap)', 9, false, self::GREY);
            if ($p['passport_last4']) {
                $y -= 12;
                $pdf->text(40, $y, 'Passport ending ' . $p['passport_last4'] . ', valid until ' . $p['passport_expiry'], 9, false, self::GREY);
            }
            $y -= 18;
        }

        $y = self::room($pdf, $y, 150) - 4;
        $pdf->text(40, $y, 'Fare breakdown (demo)', 12, true, self::INK);
        $y -= 16;
        foreach ($b['legs'] as $leg) {
            $breakdown = self::legBreakdown($leg, $b['party']);
            $pdf->text(40, $y, ($leg['leg'] === 'outbound' ? 'Outbound' : 'Return') . ' - ' . $leg['flight_number'], 9, true, self::NAVY);
            $y -= 13;
            foreach ($breakdown['lines'] as $line) {
                $pdf->text(52, $y, $line['label'] . ' x ' . $line['quantity'], 9);
                $pdf->text(430, $y, self::money($line['line_total']), 9);
                $y -= 12;
            }
            $pdf->text(52, $y, 'Seat charges', 9);
            $pdf->text(430, $y, self::money($leg['seat_charges']), 9);
            $y -= 14;
        }
        $pdf->line(40, $y + 6, 555, $y + 6);
        $pdf->text(40, $y - 6, 'Total (demo)', 10, true, self::INK);
        $pdf->text(430, $y - 6, self::money($b['total']), 10, true, self::INK);
        $y -= 26;

        if ($b['payment']) {
            $y = self::room($pdf, $y, 50);
            $pdf->text(40, $y, 'Payment', 12, true, self::INK);
            $y -= 14;
            $pdf->text(40, $y, self::METHOD[$b['payment']['method']] ?? 'Demo payment', 9);
            $pdf->text(160, $y, $b['payment']['masked_instrument'] ?? '', 9, false, self::GREY);
            $pdf->text(340, $y, 'Ref ' . $b['payment']['reference'], 9, false, self::GREY);
            $y -= 12;
            $pdf->text(40, $y, 'Paid (demo) on ' . self::date($b['payment']['paid_at']), 9, false, self::GREY);
            $y -= 22;
        }

        $y = self::room($pdf, $y, 150);
        $pdf->text(40, $y, 'Important information', 11, true, self::INK);
        $y -= 15;
        $terms = [
            'This is a simulated demonstration ticket issued by SkyRoute for academic use. It is not issued by an airline and is not valid for air travel.',
            'Check-in, baggage, and boarding rules shown are demo allowances and do not reflect any airline\'s conditions of carriage.',
            'Carry a valid government photo ID that matches the passenger name on this booking.',
            'Verify this booking with the reference and verification code below. Passport numbers are not shown on this document.',
        ];
        foreach ($terms as $t) {
            foreach (SimplePdf::wrap($t, 105) as $line) {
                $y = self::room($pdf, $y, 20);
                $pdf->text(40, $y, $line, 8, false, self::GREY);
                $y -= 11;
            }
            $y -= 3;
        }
        $y -= 6;
        $pdf->text(40, $y, 'Verify online: ' . self::verificationUrl($b['reference']), 8, false, self::NAVY);
        $pdf->text(40, $y - 12, 'Verification code: ' . self::verificationToken($b['reference']), 9, true, self::INK);
        self::footer($pdf, 'SkyRoute demo document. Simulated record, not an airline ticket.');
        return $pdf->output();
    }

    /** Generates the payment receipt PDF. Requires a successful payment on the booking. */
    public static function receiptPdf(array $b): string
    {
        $payment = $b['payment'];
        $pdf = new SimplePdf('SkyRoute payment receipt ' . $b['reference']);
        $y = self::header($pdf, 'Payment receipt', $b['reference']);

        $pdf->rect(40, 700, 515, 26, [254, 243, 199]);
        $pdf->text(50, 708, 'DEMO RECEIPT - NO REAL MONEY WAS TRANSFERRED', 11, true, [146, 64, 14]);

        $rows = [
            ['Receipt number', $payment['receipt_number'] ?? '-'],
            ['Payment reference', $payment['reference']],
            ['Booking reference', $b['reference']],
            ['Date paid (demo)', self::date($payment['paid_at'])],
            ['Method', (self::METHOD[$payment['method']] ?? 'Demo payment') . ' ' . ($payment['masked_instrument'] ?? '')],
            ['Status', 'Paid (demo simulation)'],
        ];
        $y = 668;
        foreach ($rows as [$label, $value]) {
            $pdf->text(40, $y, $label, 9, false, self::GREY);
            $pdf->text(200, $y, $value, 10, true, self::INK);
            $y -= 17;
        }

        $y -= 10;
        $pdf->text(40, $y, 'Charges', 12, true, self::INK);
        $y -= 16;
        foreach ($b['legs'] as $leg) {
            $breakdown = self::legBreakdown($leg, $b['party']);
            $pdf->text(40, $y, ($leg['leg'] === 'outbound' ? 'Outbound' : 'Return') . ' ' . $leg['flight_number'] . ' (' . self::CABIN[$leg['cabin']] . ')', 9, true, self::NAVY);
            $y -= 13;
            foreach ($breakdown['lines'] as $line) {
                $pdf->text(52, $y, $line['label'] . ' x ' . $line['quantity'], 9);
                $pdf->text(430, $y, self::money($line['line_total']), 9);
                $y -= 12;
            }
            $pdf->text(52, $y, 'Seat charges', 9);
            $pdf->text(430, $y, self::money($leg['seat_charges']), 9);
            $y -= 18;
        }
        $pdf->line(40, $y + 8, 555, $y + 8);
        $pdf->text(40, $y - 6, 'Amount paid (demo)', 12, true, self::INK);
        $pdf->text(400, $y - 6, self::money($payment['amount']), 12, true, self::INK);
        $y -= 40;

        foreach (SimplePdf::wrap('Simulated payment for an academic demonstration. No bank, card, or UPI account was charged. This receipt is not a tax invoice.', 105) as $line) {
            $pdf->text(40, $y, $line, 8, false, self::GREY);
            $y -= 11;
        }
        self::footer($pdf, 'SkyRoute demo receipt. Generated ' . gmdate('d M Y H:i') . ' UTC.');
        return $pdf->output();
    }

    private static function header(SimplePdf $pdf, string $subtitle, string $reference): float
    {
        $pdf->rect(0, 742, SimplePdf::PAGE_W, 100, self::NAVY);
        $pdf->text(40, 800, 'SkyRoute', 24, true, [255, 255, 255]);
        $pdf->text(40, 782, $subtitle, 10, false, self::SKY);
        $pdf->text(380, 800, 'BOOKING REFERENCE', 8, true, self::SKY);
        $pdf->text(380, 782, $reference, 18, true, [255, 255, 255]);
        return 660;
    }

    private static function footer(SimplePdf $pdf, string $text): void
    {
        $pdf->line(40, 52, 555, 52, [226, 232, 240]);
        $pdf->text(40, 38, $text, 7, false, self::GREY);
    }

    /** Starts a new page when fewer than $needed points remain. Returns the y position to continue from. */
    private static function room(SimplePdf $pdf, float $y, float $needed): float
    {
        if ($y - $needed < 70) {
            $pdf->addPage();
            return 790;
        }
        return $y;
    }

    private static function legCard(SimplePdf $pdf, array $leg, float $y): float
    {
        $h = 116;
        $y = self::room($pdf, $y, $h + 10);
        $pdf->outline(40, $y - $h, 515, $h, [148, 163, 184], 0.8);
        $pdf->rect(40, $y - $h, 5, $h, self::NAVY);

        $dep = new DateTimeImmutable($leg['departure_local']);
        $arr = new DateTimeImmutable($leg['arrival_local']);
        $minutes = intdiv($arr->getTimestamp() - $dep->getTimestamp(), 60);

        $pdf->text(58, $y - 20, strtoupper($leg['leg']) . '  -  ' . $leg['flight_number'] . '  -  ' . self::CABIN[$leg['cabin']] . '  -  ' . $leg['airline_name'], 9, true, self::NAVY);
        $pdf->text(58, $y - 52, $leg['origin']['iata_code'], 22, true, self::INK);
        $pdf->text(58, $y - 66, $leg['origin']['city'], 9, false, self::GREY);
        $pdf->text(160, $y - 46, '->', 14, true, self::GREY);
        $pdf->text(230, $y - 52, $leg['destination']['iata_code'], 22, true, self::INK);
        $pdf->text(230, $y - 66, $leg['destination']['city'], 9, false, self::GREY);
        $pdf->text(58, $y - 88, $dep->format('H:i') . '   ' . $dep->format('d M Y'), 10, true, self::INK);
        $pdf->text(230, $y - 88, $arr->format('H:i') . '   ' . $arr->format('d M Y'), 10, true, self::INK);

        $pdf->text(380, $y - 52, 'Duration ' . intdiv($minutes, 60) . 'h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm', 9, false, self::GREY);
        $pdf->text(380, $y - 66, 'Check-in ' . $leg['baggage']['check_in_kg'] . ' kg', 9, false, self::GREY);
        $pdf->text(380, $y - 80, 'Cabin ' . $leg['baggage']['cabin_kg'] . ' kg', 9, false, self::GREY);
        $pdf->text(380, $y - 96, 'Demo flight', 8, true, self::RED);
        return $y - $h - 14;
    }

    /** Breakdown for one leg, recomputed from snapshot values with the same rules as the booking. */
    private static function legBreakdown(array $leg, array $party): array
    {
        return PricingService::breakdown(
            PricingService::toPaise($leg['base_per_adult']),
            PricingService::toPaise($leg['taxes_per_adult']),
            (int) $party['adults'],
            (int) $party['children'],
            (int) $party['infants']
        );
    }

    private static function money(float|string $amount): string
    {
        return 'INR ' . number_format((float) $amount, 2, '.', ',');
    }

    private static function date(?string $iso): string
    {
        return $iso ? (new DateTimeImmutable($iso))->format('d M Y H:i') : '-';
    }

    private static function statusLabel(string $status): string
    {
        return [
            'PENDING_PAYMENT' => 'Awaiting payment', 'CONFIRMED' => 'Confirmed',
            'CANCELLED' => 'Cancelled', 'EXPIRED' => 'Expired', 'REFUNDED' => 'Refunded',
        ][$status] ?? $status;
    }

    private static function maskName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [$name];
        $first = array_shift($parts);
        $last = $parts ? mb_substr(end($parts), 0, 1) . '.' : '';
        return trim($first . ' ' . $last);
    }
}
