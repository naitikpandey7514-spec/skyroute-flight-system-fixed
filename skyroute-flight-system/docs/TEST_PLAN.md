# Test Plan and Coverage

## How to run everything

| Layer | Command | Needs |
|---|---|---|
| PHP syntax | `find backend -name '*.php' -print0 \| xargs -0 -n1 php -l` | PHP 8.2 |
| PHP unit tests | `php backend/bin/test.php` | PHP 8.2. No database. |
| Frontend unit tests | `cd frontend && npm test` | Node 20 |
| Frontend build | `cd frontend && npm run build` | Node 20 |
| Configuration check | `php backend/bin/check_config.php` | Server environment |
| API smoke tests | `backend/tests/*.sh` | Running API with migrated, seeded PostgreSQL. `bash`, `curl`, `python3`. |

The continuous integration workflow runs the first four. The smoke tests need a database and must be run against a real environment.

## Automated coverage

### Unit tests (`backend/tests/Unit`)

| Area | Covered behaviour |
|---|---|
| Pricing | Family totals, infant rule, money rounding |
| Validation | Length bounds, email, impossible dates, choice lists, exception with field details |
| Passwords | Policy rules, common passwords, email-name rule, hash and verify |
| Geography | Great-circle distance, zero distance |
| Assistant safety | Card-number detection (Luhn), emergency detection, client system messages dropped, input length and control-character handling, FAQ matching |
| Data helpers | PostgreSQL array parsing |
| PDF | Document structure, cross-reference offsets, non-ASCII transliteration |

### Frontend unit tests (`frontend/src/__tests__`)

| Area | Covered behaviour |
|---|---|
| Formatting | Durations, stops, query-parameter cleaning, rupee formatting |
| Flight search | Same airports, past dates, return before departure, traveller limits, adult and infant rules |
| Password checklist | Short passwords, email-name rule, compliant passwords |

### API smoke tests (`backend/tests`)

| Script | Covers |
|---|---|
| `auth_smoke.sh` | Registration rules, sessions, CSRF, role escalation attempts, login enumeration, origin blocking |
| `flight_search_smoke.sh` | Search validation, sorting, filters, fare breakdown total |
| `booking_smoke.sh` | Quoting, concurrent seat race (one 201, one 409), idempotency, ownership, release |
| `payment_smoke.sh` | Payment validation, scenarios, confirmation, idempotent processing, PDFs, verification |
| `trips_smoke.sh` | Cancellation quote and execution, refund status, reschedule rules, filters |
| `admin_smoke.sh` | Role enforcement, dashboard, flight validation, aircraft conflicts, role-change protection |
| `explore_smoke.sh` | Flight status, distances, nearby airports, destinations, planner, saved plans |
| `support_smoke.sh` | Assistant safety and fallback, support requests, ownership, attachments, staff closure |

## Requirement traceability (specification section 23)

| Required test | Where it is covered | Status |
|---|---|---|
| Registration and login | `auth_smoke.sh` | Written, not executed |
| Invalid credentials | `auth_smoke.sh` | Written, not executed |
| Passenger and admin authorization | `auth_smoke.sh`, `admin_smoke.sh`, `support_smoke.sh` | Written, not executed |
| Flight search and filters | `flight_search_smoke.sh`, search unit tests | Written, not executed |
| Fare calculation | `PricingServiceTest`, `flight_search_smoke.sh` | Unit tests run in CI |
| Seat selection | `booking_smoke.sh` | Written, not executed |
| Concurrent seat booking | `booking_smoke.sh` (race test) | Written, not executed. Most important test to run. |
| Booking creation | `booking_smoke.sh` | Written, not executed |
| Failed payments | `payment_smoke.sh` | Written, not executed |
| Successful demo payments | `payment_smoke.sh` | Written, not executed |
| Duplicate payment attempts | `payment_smoke.sh` (idempotency) | Written, not executed |
| PDF ticket generation | `payment_smoke.sh`, `PgArrayAndPdfTest` | Unit test runs in CI; API test not executed |
| Booking ownership | `booking_smoke.sh`, `trips_smoke.sh`, `support_smoke.sh` | Written, not executed |
| Cancellation and refund rules | `trips_smoke.sh` | Written, not executed |
| Flight-status display | `explore_smoke.sh` | Written, not executed |
| Support ticket creation | `support_smoke.sh` | Written, not executed |
| AI fallback behaviour | `support_smoke.sh`, `SupportSafetyTest` | Partly run in CI |
| PostgreSQL constraints | Covered by smoke tests through application paths | Not tested directly. Add SQL-level tests for constraint violations. |
| Mobile responsiveness | Manual | Not automated. Use a device lab or Playwright. |

## Gaps

- No browser end-to-end tests (for example Playwright). These are the next addition for the booking and payment journeys.
- No direct database constraint tests.
- No load or performance tests.
- Accessibility has been designed for (labels, roles, focus styles) but not audited with a tool.

## Before a release

1. CI green on the unit tests and the frontend build.
2. Every smoke script green against staging.
3. Manual pass on desktop and a phone-sized viewport for the booking journey, the admin portal, and the support chat.
4. `check_config.php` reports no blocking problems against the production environment.
