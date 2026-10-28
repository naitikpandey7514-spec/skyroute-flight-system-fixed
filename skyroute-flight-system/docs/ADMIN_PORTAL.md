# Admin Portal (Staff Console)

## Roles and permissions

Enforced on the server in every handler with `AuthService::requireRole()`. The UI hides links as a convenience only.

| Area | Passenger | Operations | Administrator |
|---|---|---|---|
| Dashboard and operations report | — | read | read |
| Flights: list and detail | — | read | read |
| Flights: create, edit, fares | — | — | write |
| Flights: status changes, delays, cancellation | — | write | write |
| Aircraft and airports | — | read | write |
| Fare rules | — | read | write |
| Bookings: search and detail | — | read | read |
| Reschedule requests: approve, reject | — | write | write |
| Crew and rosters | — | read | write |
| Users: list | — | — | read |
| Users: activate, deactivate, change role | — | — | write (role change needs password) |
| Audit log | — | — | read |

## Flights

- **Create:** the origin and destination must be active airports, departure must be in the future, the arrival must be after departure within 24 hours, and the aircraft must be active with no maintenance window or overlapping flight. Fares are generated from distance and the aircraft's cabins, and one seat inventory row is created per seat.
- **Edit:** changing the aircraft is refused if there are active bookings. Changing times notifies passengers with active bookings.
- **Status:** `scheduled`, `boarding`, `departed`, `in_flight`, `delayed` (with delay minutes), `landed`. Every change is recorded in `flight_status_history` and the audit log. Delays notify passengers.
- **Cancel:** requires a reason of at least five characters. Every booking on the flight is handled:
  - Confirmed bookings are cancelled with a full refund (demo) and a refund record. Round trips are cancelled as a whole.
  - Pending bookings are cancelled and their held seats released.
- **Fares:** changing a fare affects new bookings only. Existing bookings keep the price they were made at (stored on the booking).

## Fleet

- Aircraft are created with their cabin layouts, which generate the seat map.
- A maintenance window is refused if any flight overlaps it.
- An aircraft cannot be retired while it has upcoming flights.

## Bookings and reschedule approvals

Approving a request:

1. locks the request and the booking,
2. checks that the new flight is still valid on the same route and that the booking does not already include it,
3. releases the old seats for that leg,
4. allocates seats on the new flight in the same cabin, front to back, skipping rows locked by other transactions,
5. recalculates the leg price from the new flight's fare and updates the booking total,
6. marks the request approved and notifies the passenger.

**Limitation:** the change fee and fare difference are recorded and shown to the passenger, but they are not collected or refunded. A real payment step is needed.

## Users and crew

- Role changes require the administrator's current password in the request. The user's sessions end, so the new role applies at the next login.
- Administrators cannot change their own role or deactivate themselves.
- Crew assignments are checked against licence expiry, a minimum of 10 hours' rest between duties, overlapping duties, and a 13-hour daily duty limit. Duty runs from 60 minutes before departure to 30 minutes after arrival. All broken rules are listed.
- The daily duty limit uses the UTC calendar day. Local-day rules and regulatory limits must be checked with a qualified aviation specialist before any real use.

## Operations

- Lists delayed and cancelled flights, schedule conflicts (overlapping flights on one aircraft), maintenance windows, grounded aircraft, and suggested alternatives for cancelled flights. Suggestions are same-route flights on the same UTC date with economy seats left.
- Alternatives are suggestions only. Passengers accept a change through a reschedule request.

## Audit log

Every administrative change writes an entry with actor, role, action, entity, and non-sensitive details (for example old and new values). The log is append-only from the application's point of view. Restricting database access is still required in production.

## Known limitations

- Destination management (CRUD) and the AI scheduling assistant are not included. Rules-based checks are implemented; the AI suggestion layer is not.
- Staff role changes are not approved by a second administrator (dual control). Recommended for production.
- Fare history is in the audit log but has no dedicated view.
- No refunds are created for airline changes other than cancellations.
- The admin dashboard shows demo revenue only.
- Creating the first administrator needs `bin/create_admin.php`. There is no default account.
