<?php
declare(strict_types=1);

namespace SkyRoute\Services;

/**
 * Support knowledge base. Facts here must match the policies in the code (cancellation, refunds, seat holds).
 * Demo rules are labelled as demo rules.
 */
final class FaqKnowledge
{
    public static function entries(): array
    {
        return [
            ['id' => 'booking', 'question' => 'How do I book a flight?', 'keywords' => ['book', 'booking', 'reserve', 'ticket buy', 'search'],
                'answer' => 'Search on the home page, pick a flight, choose seats, check the review page, and confirm. Your seats are held for 15 minutes while you pay.',
                'link' => '/', 'link_label' => 'Search flights'],
            ['id' => 'seats', 'question' => 'How do seat choices work?', 'keywords' => ['seat', 'window', 'aisle', 'middle', 'exit row', 'legroom'],
                'answer' => 'Each passenger picks a seat on each flight from the live seat map. Some seats, such as exit rows and extra legroom, carry a demo charge shown before you confirm.',
                'link' => '/', 'link_label' => 'Search flights'],
            ['id' => 'baggage', 'question' => 'What are the baggage allowances?', 'keywords' => ['baggage', 'luggage', 'bag', 'kg', 'cabin bag', 'check in bag'],
                'answer' => 'Allowances depend on the fare. Each flight page shows the check-in and cabin allowance for every cabin. These are demo allowances, not any airline\'s rules.',
                'link' => null, 'link_label' => null],
            ['id' => 'cancellation', 'question' => 'How does cancellation work?', 'keywords' => ['cancel', 'cancellation', 'cancel my booking', 'call off'],
                'answer' => 'You can cancel a confirmed booking in My Trips. Cancellation closes 2 hours before departure. Inside 24 hours fares are non-refundable (demo rule). Otherwise the refund is the fare less the fee for each fare class. Seat charges are refunded in full. The quote shows the exact amount before you confirm.',
                'link' => '/trips', 'link_label' => 'Open My Trips'],
            ['id' => 'refund', 'question' => 'When will I get my refund?', 'keywords' => ['refund', 'money back', 'reimburse', 'return my money'],
                'answer' => 'Refunds start when a cancellation is confirmed and are shown with a reference in My Trips. In this demo they complete after a short simulated delay. Refunds are only created through cancellations; the assistant cannot promise or create one.',
                'link' => '/trips', 'link_label' => 'Open My Trips'],
            ['id' => 'reschedule', 'question' => 'Can I change my flight date or time?', 'keywords' => ['reschedule', 'change flight', 'change date', 'change time', 'different flight', 'postpone'],
                'answer' => 'Open the booking, choose Request reschedule, and pick a flight on the same route. Our team reviews the request before anything changes. The change fee is shown before you submit. Not every fare allows changes.',
                'link' => '/trips', 'link_label' => 'Open My Trips'],
            ['id' => 'tickets', 'question' => 'Where is my e-ticket?', 'keywords' => ['ticket', 'e-ticket', 'pdf', 'download', 'print', 'boarding pass'],
                'answer' => 'E-tickets are available after payment is confirmed. Download the PDF from the booking page or print the ticket view. Demo tickets are marked "not valid for air travel". Boarding passes come from an airline, which this demo is not.',
                'link' => '/trips', 'link_label' => 'Open My Trips'],
            ['id' => 'payment', 'question' => 'My payment failed. What now?', 'keywords' => ['payment', 'declined', 'failed', 'charged', 'upi', 'card', 'payment not working'],
                'answer' => 'Payments in this build are simulated. If an attempt is declined or cancelled, no booking is confirmed and no money is taken. Try another method before your seat hold expires. If you believe money was taken, open a payment-failure request so our team can check.',
                'link' => '/support', 'link_label' => 'Contact our team'],
            ['id' => 'status', 'question' => 'How do I check my flight status?', 'keywords' => ['status', 'delay', 'delayed', 'late', 'on time', 'cancelled flight', 'where is my flight'],
                'answer' => 'Use Flight Status with the flight number, a route such as DEL-BOM, or an airport code. Status comes from our demo schedule. There is no live airline feed, so check the airline before you travel.',
                'link' => '/status', 'link_label' => 'Check flight status'],
            ['id' => 'airports', 'question' => 'Which airports do you serve?', 'keywords' => ['airport', 'terminal', 'gate', 'iata', 'code', 'city airport'],
                'answer' => 'The demo covers major Indian airports and several international ones. Search by city, airport name, IATA code, or state. The route explorer shows nearby airports.',
                'link' => '/explore/routes', 'link_label' => 'Open route explorer'],
            ['id' => 'travel_prep', 'question' => 'What should I prepare before travelling?', 'keywords' => ['prepare', 'travel', 'documents', 'visa', 'passport', 'id', 'before i fly'],
                'answer' => 'Carry a government photo ID that matches the name on your booking. International trips need a valid passport and any visas for the destination. Check official government sources for entry rules, because they change.',
                'link' => null, 'link_label' => null],
            ['id' => 'destinations', 'question' => 'Where should I go?', 'keywords' => ['destination', 'suggest', 'where to go', 'trip idea', 'itinerary', 'holiday', 'vacation'],
                'answer' => 'Explore destinations for ideas, a sample itinerary, and an estimated daily budget. Budgets are estimates and exclude flights and hotels.',
                'link' => '/explore', 'link_label' => 'Explore destinations'],
            ['id' => 'account', 'question' => 'How do I change my password or details?', 'keywords' => ['password', 'account', 'profile', 'login', 'log in', 'email', 'mobile'],
                'answer' => 'Go to your profile to update contact details, travel preferences, and password. Changing your password signs you out of other devices.',
                'link' => '/profile', 'link_label' => 'Open profile'],
            ['id' => 'human', 'question' => 'Can I talk to a person?', 'keywords' => ['complaint', 'complain', 'human', 'agent', 'person', 'speak to someone', 'manager', 'problem', 'issue', 'escalate'],
                'answer' => 'Yes. Open a support request and describe the issue. A team member replies in your request. You can follow progress and reply there.',
                'link' => '/support', 'link_label' => 'Contact our team'],
        ];
    }

    /** Entries ranked by keyword matches in the user's message. */
    public static function match(string $message, int $limit = 2): array
    {
        $text = mb_strtolower($message);
        $scored = [];
        foreach (self::entries() as $e) {
            $score = 0;
            foreach ($e['keywords'] as $k) {
                if (str_contains($text, $k)) {
                    $score += strlen($k) > 4 ? 2 : 1;
                }
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'entry' => $e];
            }
        }
        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);
        return array_map(fn (array $s) => $s['entry'], array_slice($scored, 0, $limit));
    }
}
