# My Trips, Cancellations, Refunds, and Reschedule Requests

## Cancellation policy (demo rules)

Configured in `backend/config/app.php` under `cancellation`. These are demo values, not any airline's conditions of carriage.

| Rule | Value |
|---|---|
| Who can cancel | Owner of the booking, and only when the booking is `CONFIRMED` |
| Cut-off | No cancellation within `cutoff_minutes` (120) of the first departure |
| Non-refundable window | Within `full_fee_within_hours` (24) of departure, fares are non-refundable |
| Otherwise | Each leg refunds its fare less that fare class's cancellation fee (economy 50%, premium economy 30%, business 15%, first 0%) |
| Seat charges | Refunded in full in every case |
| Scope | Cancelling a round trip cancels both legs |

The quote and the cancellation call the same `CancellationService::evaluate()` method, so the amount on screen is the amount recorded. Fare rule values are copied onto each booking leg at booking time, so later changes to fare classes do not affect existing bookings.

## Cancellation flow

1. `POST /api/bookings/{id}/cancellation/quote` returns eligibility, per-leg fee, refund amount, the rule that applies, and the refund method (masked).
2. `POST /api/bookings/{id}/cancel` with an optional reason. This:
   - locks the booking row,
   - records the cancellation with the amounts used,
   - sets the booking to `CANCELLED` and releases its seats,
   - creates a refund in `processing` status if the amount is above zero,
   - notifies the passenger.
3. A repeated cancel returns the existing cancellation (`replayed: true`) and does not create another refund.

## Simulated refunds

- A refund (`RFN` reference) is `processing` until `complete_after`, which is `REFUND_DELAY_SECONDS` (default 60) after cancellation.
- Completion runs as a sweep on booking and refund reads and from `bin/process_refunds.php`. The sweep uses `FOR UPDATE SKIP LOCKED`, so parallel runs do not complete the same refund twice.
- Completion sends a notification. Nothing moves to any bank or card. Every refund response carries `demo: true` and a notice.
- `GET /api/refunds/{id}` is available to the owner only.
- `POST /api/refunds` is not implemented. Refunds are created only by cancellation, which is the only supported path in this build.

## Reschedule requests

- A passenger proposes another flight on the same route for one leg, in the booked cabin.
- Rules: the booking is confirmed, the fare allows rescheduling, the leg is more than `reschedule.cutoff_minutes` (120) away, the new flight has enough seats for the party, and there is no other pending request for that leg.
- The quote shows a change fee (a percentage of the original fare, per fare class) and the fare difference. A cheaper flight creates no refund in this demo.
- The request is `pending` until operations staff approve or reject it (Phase 8). Nothing on the booking changes before approval. Seats are not moved by a request.
- Passengers can withdraw a pending request. Only one pending request per leg is allowed (partial unique index).

## Timeline

The booking page builds its timeline from stored timestamps: created, payment confirmed, reschedule requested and decided, cancelled, refund started and completed, and seat hold expired. No separate event table is needed.

## Booking list filters

`GET /api/bookings` accepts:

- `period`: `upcoming`, `past`, or `all` (by the first departure)
- `status`: `any`, `PENDING_PAYMENT`, `CONFIRMED`, `CANCELLED`, `EXPIRED`, or `REFUNDED`
- `q`: matches the booking reference or a passenger name (up to 60 characters, wildcards escaped)

## Known limitations

- Staff approval of reschedule requests is Phase 8. Until then, requests stay pending.
- Refunds are simulated only. A real refund needs a payment provider's refund API and reconciliation.
- Partial cancellation (one passenger or one leg) is not supported.
- Taxes are refunded as part of the fare less the fee. Statutory tax treatment is not modelled.
