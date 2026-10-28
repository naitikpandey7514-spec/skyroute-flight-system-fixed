# SkyRoute API Documentation

Base URL (development): `http://localhost:8000/api`

All responses are JSON.

- Success: `{ "data": ..., "meta": ... }`
- Error: `{ "error": { "code": "...", "message": "...", "details": {} } }`

## Implemented endpoints (Phase 1)

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/health` | Public | Checks API and PostgreSQL connectivity. |
| GET | `/api/airports?q=` | Public | Searches active airports by name, city, IATA code, state, or country. Returns up to 50 results. |
| GET | `/api/airports/{id}` | Public | Returns one active airport. |

### GET /api/airports

Query parameters:
- `q` (optional, max 60 characters). Letters, digits, spaces, `.`, `'`, `(`, `)`, `-` only.

Example:
```
GET /api/airports?q=mum
```
```json
{
  "data": [
    {
      "id": 2,
      "iata_code": "BOM",
      "icao_code": "VABB",
      "name": "Chhatrapati Shivaji Maharaj International Airport",
      "city": "Mumbai",
      "state": "Maharashtra",
      "country": "India",
      "latitude": 19.0896,
      "longitude": 72.8656,
      "time_zone": "Asia/Kolkata"
    }
  ]
}
```

Errors: `422 validation_failed` for an over-long or disallowed search term.

### GET /api/health

Returns `200` with `{"status":"ok","database":"ok"}`, or `503 database_unavailable` if PostgreSQL cannot be reached.

## Authentication and profile (Phase 3)

Cookies: `skyroute_session` (HttpOnly). Unsafe requests from a logged-in user must send `X-CSRF-Token`, which is returned by login and `/api/auth/me`.

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/auth/me` | Session | Current user and CSRF token. Returns 401 when logged out. |
| POST | `/api/auth/register` | Public | Creates a passenger account, logs in, returns 201. Requires `full_name`, `email`, `mobile`, `date_of_birth`, `password`, `confirm_password`, `accept_terms`. Optional: `address_line`, `nationality`. |
| POST | `/api/auth/login` | Public | Body: `email`, `password`. Returns user and CSRF token. |
| POST | `/api/auth/logout` | Session + CSRF | Ends the current session. |
| POST | `/api/auth/forgot-password` | Public | Body: `email`. Always returns the same message. |
| POST | `/api/auth/reset-password` | Public (token) | Body: `token`, `password`, `confirm_password`. Single-use token. |
| GET | `/api/profile` | Session | User details and profile preferences. |
| PUT | `/api/profile` | Session + CSRF | Updates name, mobile, address, nationality, preferred cabin and seat, newsletter opt-in. |
| POST | `/api/profile/password` | Session + CSRF | Body: `current_password`, `new_password`, `confirm_password`. Signs out other devices. |
| GET | `/api/profile/passengers` | Session | Saved passengers for the current user. |
| POST | `/api/profile/passengers` | Session + CSRF | Adds a saved passenger (maximum 9). Returns 201. |
| DELETE | `/api/profile/passengers/{id}` | Session + CSRF | Deletes one of the current user's saved passengers. Other users' records return 404. |

Error codes used by these endpoints: `validation_failed` (422, with `details.fields`), `invalid_credentials` (401), `unauthenticated` (401), `csrf_failed` (403), `forbidden` (403), `account_disabled` (403), `email_taken` (409), `too_many_attempts` (429), `invalid_token` (422).

## Flights (Phase 4)

All flight data is simulated demo inventory. Responses include `demo: true` and a notice.

| Method | Path | Description |
|---|---|---|
| GET | `/api/flights/search` | One-way results for one route and one local departure date. |
| GET | `/api/flights/{id}` | Flight details, every cabin's fare, and the fare breakdown for the party. |

### GET /api/flights/search

| Parameter | Required | Values | Default |
|---|---|---|---|
| `from`, `to` | yes | 3-letter IATA codes, must differ | |
| `date` | yes | `YYYY-MM-DD`, local departure date at origin, not in the past | |
| `cabin` | no | `economy`, `premium_economy`, `business`, `first` | `economy` |
| `adults` | no | 1 to 9 | 1 |
| `children` | no | 0 to 9 | 0 |
| `infants` | no | 0 to adults | 0 |
| `stops` | no | `any`, `nonstop`, `connecting` | `any` |
| `airlines` | no | comma-separated airline codes (max 10) | all |
| `departure_bands` | no | comma-separated `early`, `morning`, `afternoon`, `evening` | all |
| `min_price`, `max_price` | no | rupees per adult, including taxes | none |
| `sort` | no | `fare`, `departure`, `duration`, `airline` | `fare` |
| `page`, `per_page` | no | `per_page` 1 to 50 | 1, 20 |

Seats are checked against adults plus children (infants do not take a seat). Flights without enough seats are hidden and counted in `meta.hidden_sold_out`.

Response: `data` is an array of flight cards. Each card includes `flight_number`, `airline`, `origin`, `destination`, `departure` and `arrival` (`local` and `utc`, ISO 8601 with offset; `arrival.day_offset` for overnight journeys), `duration_minutes`, `stops`, `baggage`, `fare` (`base`, `taxes`, `per_adult_total`, all in INR), `seats_available`, `status`, `aircraft_model`, and `is_demo`. `meta` includes `total`, paging fields, `facets` (airlines with counts, price range, stops, departure bands), and the applied filters.

### GET /api/flights/{id}

Query: `cabin`, `adults`, `children`, `infants` (same rules as search).

Returns the route with distance (straight-line), schedule, aircraft, `cabins` (fare, seats, baggage, rules for each cabin the aircraft offers), `fare_breakdown` for the selected cabin and party, and text `rules`. Returns `422 cabin_unavailable` when the cabin is not on the flight, and `404` for unknown flights.

Prices are calculated on the server. Clients must not send or override fare amounts.

## Seats and bookings (Phase 5)

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/flights/{id}/seats?cabin=` | Public | Seat map for one cabin with live status. Held seats show as `held` and do not reveal the holder. |
| POST | `/api/bookings/quote` | Session + CSRF | Validates and prices a booking. Reserves nothing. |
| POST | `/api/bookings` | Session + CSRF + `Idempotency-Key` | Reserves seats and creates a `PENDING_PAYMENT` booking. Returns 201, or 200 on replay. |
| GET | `/api/bookings` | Session | The current user's bookings. |
| GET | `/api/bookings/{id}` | Session (owner) | One booking. Other users receive 404. |
| POST | `/api/bookings/{id}/release` | Session + CSRF (owner) | Releases a `PENDING_PAYMENT` booking and its seats. |

Request body for quote and create:

```json
{
  "legs": [
    { "flight_id": 12, "cabin": "economy", "leg": "outbound" },
    { "flight_id": 40, "cabin": "economy", "leg": "return" }
  ],
  "contact": { "email": "traveller@example.com", "mobile": "+91 98765 43210" },
  "passengers": [
    { "full_name": "Asha Rao", "date_of_birth": "1988-03-14", "gender": "female",
      "nationality": "Indian", "passport_number": "", "passport_expiry": "" }
  ],
  "seats": [
    { "flight_id": 12, "passenger_index": 0, "seat_number": "14C" },
    { "flight_id": 40, "passenger_index": 0, "seat_number": "9A" }
  ],
  "expected_total": 12345.67
}
```

- `legs` has one or two entries. A second leg must fly back to the origin, depart after the first arrives, and use the same flight-leg order.
- `passenger_index` is zero-based and points into `passengers`. Infants must not have a seat.
- `passport_number` and `passport_expiry` are required on international itineraries only.
- `expected_total` is optional. If it differs from the server total, the request fails with `409 price_changed`.

Error codes specific to bookings: `seat_unavailable` (409, includes `details.seats`), `price_changed` (409, includes `details.new_total`), `idempotency_conflict` (409), `idempotency_key_required` (422), `not_releasable` (409), `cabin_unavailable` (422).

## Payments, tickets, verification, notifications (Phase 6)

All payments are DEMO simulations. Responses include `demo: true` or `provider: "demo"`.

| Method | Path | Auth | Description |
|---|---|---|---|
| POST | `/api/payments` | Session + CSRF + `Idempotency-Key` | Creates a payment attempt for a `PENDING_PAYMENT` booking. Body: `booking_id`, `method` (`upi`, `debit_card`, `credit_card`, `net_banking`, `wallet`), `details`. Returns 201 or 200 on replay. |
| POST | `/api/payments/demo-process` | Session + CSRF | Runs the simulated outcome. Body: `payment_id`, `scenario` (`success`, `failed`, `cancelled`). Terminal payments return their stored state. |
| GET | `/api/payments/{id}` | Session (owner) | Payment status and masked instrument. |
| GET | `/api/bookings/{id}/ticket` | Session (owner) | E-ticket PDF. Returns 409 `not_issued` until the booking is confirmed. |
| GET | `/api/bookings/{id}/receipt` | Session (owner) | Receipt PDF. Returns 409 `no_receipt` without a successful payment. |
| GET | `/api/verify/{reference}/{token}` | Public, rate-limited | Verifies a booking. Returns `valid`, `status`, route, and masked names. |
| GET | `/api/notifications` | Session | The user's in-app notifications. |
| POST | `/api/notifications/{id}/read` | Session + CSRF | Marks one notification as read. |

Method details (`details`):

- `upi`: `{ "vpa": "name@bank" }`
- `debit_card` / `credit_card`: `{ "card_name", "card_number", "card_expiry": "MM/YY" }`. The number is checked and discarded. CVV is not accepted.
- `net_banking`: `{ "bank": "demo_bank_a" | "demo_bank_b" | "demo_bank_c" }`
- `wallet`: `{ "wallet": "demo_wallet_a" | "demo_wallet_b" }`

Error codes: `already_paid` (409), `booking_not_payable` (409), `booking_expired` (409), `too_many_attempts` (429), `not_issued` (409), `no_receipt` (409), `idempotency_conflict` (409), `idempotency_key_required` (422).

## My trips: cancellations, refunds, reschedule requests (Phase 7)

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/bookings?period=&status=&q=` | Session | Filtered list of the user's bookings. |
| POST | `/api/bookings/{id}/cancellation/quote` | Session + CSRF | Eligibility, fees, and refund estimate. Changes nothing. |
| POST | `/api/bookings/{id}/cancel` | Session + CSRF | Cancels the booking, releases seats, and starts the simulated refund. Body: optional `reason`. Repeats return the existing cancellation. |
| GET | `/api/bookings/{id}/change-requests` | Session (owner) | Reschedule requests for a booking. |
| POST | `/api/bookings/{id}/change-requests/quote` | Session + CSRF | Quote for changing one leg. Body: `leg` (`outbound` or `return`), `flight_id`. |
| POST | `/api/bookings/{id}/change-requests` | Session + CSRF | Creates a pending reschedule request. Body: `leg`, `flight_id`, optional `reason`. Returns 201. |
| POST | `/api/change-requests/{id}/withdraw` | Session + CSRF (owner) | Withdraws a pending request. |
| GET | `/api/refunds/{id}` | Session (owner) | Simulated refund status. |

Error codes: `not_cancellable` (409), `not_reschedulable` (409), `change_pending` (409), `not_pending` (409), `reschedule_not_allowed` (409 when the fare forbids it, shown as the quote reason).

## Admin portal (Phase 8)

All routes need a session. Role requirements are listed per row. Writes need the CSRF header. Responses and errors follow the standard envelope. See `docs/ADMIN_PORTAL.md` for the permission matrix.

| Method | Path | Roles |
|---|---|---|
| GET | `/api/admin/dashboard` | admin, operations |
| GET | `/api/admin/operations` | admin, operations |
| GET | `/api/admin/audit-logs?action=&entity=&limit=` | admin |
| GET | `/api/admin/flights?date=&status=&q=` | admin, operations |
| POST | `/api/admin/flights` | admin |
| GET | `/api/admin/flights/{id}` | admin, operations |
| PUT | `/api/admin/flights/{id}` | admin |
| POST | `/api/admin/flights/{id}/status` | admin, operations |
| POST | `/api/admin/flights/{id}/cancel` | admin, operations |
| PUT | `/api/admin/flights/{id}/fares/{cabin}` | admin |
| GET / POST | `/api/admin/aircraft` | read: admin, operations; create: admin |
| PUT | `/api/admin/aircraft/{id}` | admin |
| POST | `/api/admin/aircraft/{id}/maintenance` | admin |
| GET / POST | `/api/admin/airports` | read: admin, operations; create: admin |
| PUT | `/api/admin/airports/{id}` | admin |
| GET | `/api/admin/fare-classes` | admin, operations |
| PUT | `/api/admin/fare-classes/{id}` | admin |
| GET | `/api/admin/bookings?q=&status=` | admin, operations |
| GET | `/api/admin/bookings/{id}` | admin, operations |
| GET | `/api/admin/change-requests?status=` | admin, operations |
| POST | `/api/admin/change-requests/{id}/approve` | admin, operations |
| POST | `/api/admin/change-requests/{id}/reject` | admin, operations (note required) |
| GET | `/api/admin/users?q=&role=` | admin |
| PUT | `/api/admin/users/{id}/status` | admin |
| PUT | `/api/admin/users/{id}/role` | admin (body needs `admin_password`) |
| GET / POST | `/api/admin/crew` | read: admin, operations; create: admin |
| PUT | `/api/admin/crew/{id}` | admin |
| GET | `/api/admin/roster?from=&to=` | admin, operations |
| POST | `/api/admin/roster` | admin (body: `crew_id`, `flight_id`) |
| DELETE | `/api/admin/roster/{id}` | admin |

Error codes added in this phase: `aircraft_conflict`, `aircraft_unavailable`, `maintenance_conflict`, `duplicate_flight`, `has_bookings`, `flight_cancelled`, `already_cancelled`, `roster_violation` (includes `details.violations`), `insufficient_seats`, `already_on_booking`, `flight_unavailable`, `self_action`, `self_role_change`, `has_flights`.

## Flight status, routes, destinations, planner (Phase 9)

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/flight-status/search?q=&date=` | Public | Search by flight number, route (DEL-BOM), or airport. |
| GET | `/api/flights/{id}/status` | Public | Status, times, data source, and simulated tracking (for departed, in-flight, and landed flights only). |
| GET | `/api/routes/distance?from=&to=` | Public | Straight-line distance and an estimated flight time model. Flown and road distances are reported as not configured. |
| GET | `/api/routes/compare?from=&to=DEL,BOM` | Public | Distances from one origin to up to six destinations. |
| GET | `/api/airports/{iata}/nearby?radius=` | Public | Airports within a radius (km, 10 to 1000). |
| GET | `/api/destinations?q=&tag=` | Public | Published destinations. |
| GET | `/api/destinations/{slug}` | Public | Destination with attractions and budget estimate. |
| POST | `/api/trip-plans/preview` | Public | Builds an itinerary and estimate. Saves nothing. |
| POST | `/api/trip-plans` | Session + CSRF | Saves a plan. Returns 201. |
| GET | `/api/trip-plans` | Session | The user's saved plans. |
| GET | `/api/trip-plans/{id}` | Session (owner) | One saved plan. |
| DELETE | `/api/trip-plans/{id}` | Session + CSRF (owner) | Deletes a saved plan. |
| POST | `/api/admin/destinations` | Admin | Publishes a destination. |
| PUT | `/api/admin/destinations/{id}` | Admin | Updates a destination's details. |

Errors: `422 validation_failed` for invalid codes, dates, interests, or planner limits (planner plans are limited to 14 days).

## Support, assistant, and staff queue (Phase 10)

| Method | Path | Auth | Description |
|---|---|---|---|
| GET | `/api/support/faq` | Public | Support knowledge base. |
| POST | `/api/ai/chat` | Public (personalised if signed in) | Body: `messages` (user and assistant turns only). Returns `reply`, `mode` (`ai`, `rules`, or `safety`), `sources`, `actions`, `notice`. Rate limited. |
| GET | `/api/support/tickets` | Session | The user's support requests. |
| POST | `/api/support/tickets` | Session + CSRF | Creates a request. Body: `category`, `subject`, `body`, optional `booking_id` (owned). Returns 201. |
| GET | `/api/support/tickets/{id}` | Session (owner) | Request with customer-visible messages and attachments. |
| POST | `/api/support/tickets/{id}/messages` | Session + CSRF (owner) | Customer reply. Refused on closed requests (409). |
| POST | `/api/support/tickets/{id}/attachments` | Session + CSRF (owner) | Body: `filename`, `content_base64`. JPG, PNG, or PDF, 2 MB maximum. |
| GET | `/api/support/attachments/{id}` | Session (owner or staff) | Downloads an attachment. |
| GET | `/api/admin/support/tickets?status=&category=&priority=&mine=1` | Admin, operations | Staff queue. |
| GET | `/api/admin/support/tickets/{id}` | Admin, operations | Request including internal notes. |
| POST | `/api/admin/support/tickets/{id}/messages` | Admin, operations | Body: `body`, `internal`. |
| PATCH | `/api/admin/support/tickets/{id}` | Admin, operations | Body: `status`, `priority`, `assign_to_me`, `note` (required when closing). |
| POST | `/api/admin/flights/{id}/notify` | Admin, operations | Body: `message` (10 to 300 characters). In-app notice to passengers on the flight. |

Error codes: `ticket_closed` (409), `attachment_limit` (422), `too_many_attempts` (429).

## Planned endpoints

Endpoints from the specification (authentication, flights, bookings, payments, refunds, support, AI, notifications, admin) are added phase by phase. Each one is documented here only when it is implemented and registered in `backend/routes/api.php`.
