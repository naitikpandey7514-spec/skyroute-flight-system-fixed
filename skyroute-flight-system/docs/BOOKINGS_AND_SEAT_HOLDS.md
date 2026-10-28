# Bookings, Seat Holds, and Concurrency

## Booking lifecycle

| Status | Meaning | Seats | Set by |
|---|---|---|---|
| `PENDING_PAYMENT` | Created and holding seats. Payment is not yet recorded. | Held until `expires_at` | `POST /api/bookings` |
| `CONFIRMED` | Payment verified (Phase 6). | Booked | Payment flow (Phase 6) |
| `CANCELLED` | Released by the passenger before payment, or cancelled later (Phase 7). | Released | `POST /api/bookings/{id}/release` |
| `EXPIRED` | Hold time ran out before payment. | Released | Expiry sweep |
| `REFUNDED` | Paid booking refunded (Phase 7). | Released | Refund flow |

Booking status and payment status are separate. Payment records are added in Phase 6.

## Creating a booking

1. The client sends `POST /api/bookings/quote` to validate and price the request. Quoting reserves nothing.
2. The client shows the server's breakdown and asks the traveller to confirm.
3. The client sends `POST /api/bookings` with an `Idempotency-Key` header and `expected_total` set to the quoted total.
4. The server re-runs all validation and pricing inside a transaction, then locks the seats and writes the booking.

The server ignores any client-supplied fare. If `expected_total` no longer matches, the server returns `409 price_changed` with the new total, and nothing is written.

## How double-booking is prevented

Three layers protect each seat:

1. **Row locks.** Inside the transaction, the server selects the seat rows with `FOR UPDATE OF fs`. Locks are taken in ascending `flight_seats.id` order. Two requests for the same seat therefore queue, and the second one sees the first one's hold after the first commits.
2. **Status check after the lock.** A seat is accepted only if it is `available`, or `held` with an expired `held_until`. Anything else returns `409 seat_unavailable` and lists the conflicting seats.
3. **Database constraints.** `ck_flight_seat_hold` requires `held_until` for held seats only. `ck_flight_seat_owner` requires a `booking_id` for held and booked seats only. A partial unique index `ux_booking_seats_active_seat` allows one active assignment per seat per flight, even if application code has a bug.

Stable lock ordering prevents deadlocks when two users book overlapping flights in opposite directions.

## Idempotency

- `Idempotency-Key` must be 16 to 64 characters from `A–Z a–z 0–9 _ -`.
- A repeated request with the same key and the same canonical payload returns the original booking with HTTP 200 and `meta.replayed: true`.
- The same key with a different payload returns `409 idempotency_conflict`.
- A unique constraint on `(user_id, idempotency_key)` backs this up.

## Seat holds and expiry

- Holds last `BOOKING_HOLD_MINUTES` (default 15).
- Expired holds are released by `SeatService::releaseExpired()`. This runs before every seat map read, before every booking creation, and from `bin/release_expired_holds.php`.
- Schedule the CLI every minute as a safety net:

```bash
* * * * * cd /path/to/backend && php bin/release_expired_holds.php >> storage/logs/holds.log 2>&1
```

The sweep runs in one transaction: it marks expired bookings, deactivates their seat assignments, and frees their seats. Running it repeatedly is safe.

## Passenger data

- Traveller type is derived from date of birth on the outbound travel date: adult 12+, child 2 to 11, infant under 2. Infants have no seat and pay 10% of base with no taxes (demo rules).
- Passport numbers are checked against `^[A-Z0-9]{6,9}$`. Only the last four characters and the expiry date are stored. The full number is not written to the database, logs, or audit records.
- Passport validity must extend beyond the final arrival date.

## Duplicate prevention

A booking is rejected with `422` when the same passenger (matched by name and date of birth, case-insensitive) already has a `PENDING_PAYMENT` or `CONFIRMED` booking on the same flight. This is a per-account check.

## Known limitations

- A seat held while a passenger is still choosing seats is not reserved. Holds start only when the booking is created.
- Round-trip legs are two flights in one booking. Changing one leg later is out of scope for this phase.
- The booking reference check is a pre-insert lookup. Two concurrent inserts with the same reference would fail on the unique index and return `409 conflict`. This is extremely unlikely with 30^6 possible references.
