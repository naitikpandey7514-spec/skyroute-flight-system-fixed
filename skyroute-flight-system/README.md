# SkyRoute — Smart Flight Management & Travel Platform

SkyRoute is an academic demonstration flight booking and management system. It is **not an airline**. All flights, fares, seat maps, and payments are simulated and clearly labelled as demo data.

## Repository layout

```
skyroute-flight-system/
  frontend/      React + Vite single-page application
  backend/       PHP 8.2+ REST API (front controller in public/)
  database/      PostgreSQL migrations and seeders
  docs/          API and setup documentation
```

## Phase status

| Phase | Scope | Status |
|---|---|---|
| 1 | Project foundation: React app, PHP API, PostgreSQL connection, homepage, flight search form | Complete |
| 2 | Fleet and cabin layouts, seat maps, fare classes, per-flight fares and seat inventory, 98 demo flights | Complete |

| 3 | Registration, login, sessions, CSRF, password reset, roles, profiles, saved passengers | Complete |
| 4 | Flight search API, results with filters and sorting, flight details and fare breakdown | Complete |
| 5 | Passenger details, seat map, seat holds with expiry, concurrency-safe booking, idempotency | Complete |
| 6 | Demo payments (5 methods, simulated outcomes), confirmation, PDF e-tickets and receipts, verification, notifications | Complete |
| 7 | My Trips, cancellation policy and quotes, simulated refunds, reschedule requests, timeline, filters | Complete |
| 8 | Staff portal: dashboard, flights, fleet, airports, fares, bookings, reschedule approvals, users, crew and rosters, operations, audit log | Complete |
| 9 | Flight status (simulated tracking), route explorer with Leaflet map, destinations, trip planner, saved plans | Complete |
| 10 | AI support, complaints, disruption management | Planned |
| 11 | Unit tests, CI workflow, security review and hardening, production config check, deployment guide, Docker files | **Built in this delivery** |

Pages that belong to later phases show a labelled "planned" screen rather than a fake feature.

## Prerequisites

- Node.js 18+ and npm
- PHP 8.2+ with extensions `pdo`, `pdo_pgsql`, `json`
- PostgreSQL 14+ (local, or a managed provider such as Neon, Supabase, or Render)

## 1. Database setup

Create a database and an application role (replace the password):

```sql
CREATE ROLE skyroute_app WITH LOGIN PASSWORD 'choose-a-strong-password';
CREATE DATABASE skyroute OWNER skyroute_app;
```

## 2. Backend setup

```bash
cd backend
cp .env.example .env          # then edit DB_* and CORS_ALLOWED_ORIGINS
composer install              # optional: uses Composer autoloader if present
php bin/migrate.php --seed    # creates tables and loads all seed data
php bin/verify_seed.php       # checks seeded data against business rules
SKYROUTE_ADMIN_PASSWORD='choose-a-strong-password' php bin/create_admin.php --email=ops@example.com --name="Ops Admin"
php -S localhost:8000 -t public public/index.php
```

Verify:
```bash
curl http://localhost:8000/api/health
curl "http://localhost:8000/api/airports?q=delhi"
```

## 3. Frontend setup

```bash
cd frontend
cp .env.example .env          # leave VITE_API_BASE_URL empty in development
npm install
npm run dev                   # http://localhost:5173 (proxies /api to :8000)
npm run build                 # production build into dist/
```

If the API is not running, the search form falls back to a built-in airport list and shows an "Offline mode" note.

## Environment variables

| Variable | Where | Purpose |
|---|---|---|
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | backend | Environment and error detail level. Set `APP_DEBUG=false` in production. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SSLMODE` | backend | PostgreSQL connection. Use `require` for managed providers. |
| `CORS_ALLOWED_ORIGINS` | backend | Comma-separated frontend origins allowed to call the API. |
| `FRONTEND_URL` | backend | Used to build password reset links. |
| `SESSION_SECURE` | backend | `false` for local HTTP only. Must be `true` in production. |
| `SESSION_SAMESITE` | backend | `Lax` (default) or `None` for cross-site deployments (requires `SESSION_SECURE=true`). |
| `SESSION_IDLE_MINUTES`, `SESSION_ABSOLUTE_DAYS` | backend | Session timeouts (defaults 120 minutes and 7 days). |
| `VITE_API_BASE_URL` | frontend | API base URL in production (for example `https://api.example.com`). |

Never place database credentials, payment keys, or AI keys in frontend variables.

## Verification checklist for Phase 1

1. `php bin/migrate.php --seed` completes and prints `Done.`, and `php bin/verify_seed.php` reports all checks passed.
2. `GET /api/health` returns `status: ok`.
3. `GET /api/airports?q=mumbai` returns BOM.
4. Homepage loads at `http://localhost:5173` with no console errors.
5. Search with origin equal to destination shows a validation error.
6. Search with a past departure date is rejected.
7. Round trip with return before departure is rejected.
8. Swap button exchanges origin and destination.
9. Mobile menu opens and closes below 980px width.
10. Valid search navigates to `/search` with a summary.

## Phase 3 verification

With the API running (`BASE_URL` defaults to `http://localhost:8000`):

```bash
backend/tests/auth_smoke.sh
```

This creates one test account and checks registration rules, duplicate email, sessions, CSRF enforcement, role escalation attempts, identical login errors, logout, generic password-reset responses, and origin blocking. It needs `curl` and `python3`.

Manual checks in the browser: register, log out, log in, edit profile, change password (other sessions should be signed out), add and remove a saved passenger, request a password reset and read the link from `mail_outbox`, then complete the reset.

## Phase 4 verification

```bash
backend/tests/flight_search_smoke.sh      # validation, filters, sorting, fare breakdown
```

Browser checks: search DEL to BOM for 27 October 2026, change each filter and confirm the URL updates and the list changes, sort by each option, open a flight, switch cabins and confirm the fare breakdown changes, and try a round trip from the home page.

## Phase 5 verification

```bash
php bin/migrate.php --seed                         # applies migration 005
backend/tests/booking_smoke.sh                     # quote, concurrent seat race, idempotency, ownership, release
php bin/release_expired_holds.php                  # expiry sweep (also scheduled with cron in production)
```

The concurrency check fires two bookings for the same seat at the same moment and expects exactly one `201` and one `409`.

Browser checks: open a flight, choose Continue, enter two passengers, pick seats, review, and confirm. Then open the booking page and check the countdown. Release the booking and confirm the seat is free again on the seat map.

## Phase 6 verification

Set `APP_KEY` (32+ characters) in `backend/.env` before testing. Then run:

```bash
php bin/migrate.php --seed                  # applies migration 006
backend/tests/payment_smoke.sh              # payments, scenarios, idempotency, PDFs, verification
```

Browser checks: pay for a booking with each method, try the failed and cancelled outcomes, then succeed. Download the e-ticket and receipt, open the print view, copy the verification link and open it in a private window.

Known gaps in this phase: no QR code on the e-ticket yet, no real payment gateway, and no email or SMS delivery. See `docs/PAYMENTS_AND_TICKETS.md`.

## Phase 7 verification

```bash
php bin/migrate.php --seed                  # applies migration 007 and the extra DEL-BOM flight
backend/tests/trips_smoke.sh                # cancellation, refund status, ownership, reschedule, filters
php bin/process_refunds.php                 # completes simulated refunds whose delay has passed
```

Set `REFUND_DELAY_SECONDS=0` in the test environment to see refunds complete immediately.

## Phase 8 verification

```bash
php bin/migrate.php --seed                                  # applies migration 008
php bin/create_admin.php --email=ops@example.com --name="Ops Admin"   # set SKYROUTE_ADMIN_PASSWORD first
ADMIN_EMAIL=ops@example.com ADMIN_PASSWORD='...' backend/tests/admin_smoke.sh
cd frontend && npm install && npm run dev                   # then open /admin
```

Browser checks as an administrator: the dashboard loads with charts, create a flight (it should appear with fares and seats), open it and change its status, edit a fare, add a maintenance window that overlaps a flight (it should be refused), approve a reschedule request from Bookings, schedule crew and try an assignment that breaks rest rules, and read the audit log. Log in as operations staff and confirm the write controls are hidden.

Known gaps: destination management and the AI scheduling assistant are not built; see `docs/ADMIN_PORTAL.md`.

## Phase 9 verification

```bash
cd frontend && npm install                          # adds leaflet
cd ../backend && php bin/migrate.php --seed         # migration 009, destinations, 4 reference airports
SEARCH_DATE=2026-10-27 tests/explore_smoke.sh
```

Browser checks: search flight X1 101 on 27 October, open it, and confirm the status is labelled as demo data. Open the route explorer, pick Delhi and Mumbai, check the distance and the disabled flown and road rows, and compare several destinations. Open Goa, build a three-day itinerary, and save it while signed in.

Known gaps: no live aviation or routing data, simulated tracking only, no SMS, email, or WhatsApp alerts, and no AI itinerary layer. See `docs/EXPLORE_STATUS_TRACKING.md`.

## Phase 10 verification

```bash
php bin/migrate.php --seed                  # applies migration 010
backend/tests/support_smoke.sh              # add ADMIN_EMAIL and ADMIN_PASSWORD for staff checks
```

Optional AI mode: set `AI_PROVIDER=anthropic` and `AI_API_KEY` on the server, then ask the assistant a policy question and confirm it answers in AI mode. Without a key, the rules-based assistant runs.

Browser checks: open the floating assistant, ask about refunds, and follow the button it offers. Open a support request with an attachment, reply to it, and check the staff queue as an operations user. Confirm internal notes are hidden from the customer.

Known gaps: staff refunds from support, malware scanning on uploads, and tested AI mode. See `docs/SUPPORT_AND_AI.md`.

## Phase 11: tests, hardening, deployment

```bash
php backend/bin/test.php                    # PHP unit tests, no database needed
cd frontend && npm install && npm test && npm run build
php backend/bin/check_config.php            # run on the server with production .env
```

Docker (local stack): `docker compose up --build`, then run `docker compose exec api php bin/migrate.php --seed`.

Read these before deploying:
- `docs/DEPLOYMENT_GUIDE.md`: hosts, environment values, cron jobs, and the verification sequence.
- `docs/SECURITY_REVIEW.md`: what was reviewed and what remains open. The open items must be handled before real customers.
- `docs/TEST_PLAN.md`: what is tested automatically, what is covered by smoke tests, and what has not been executed in this build.

## Demo data policy

Airports are public reference data. Airlines, aircraft, flights, fares, and seat maps are fictional sample data labelled as demo. See `docs/DEMO_DATA.md` for the full policy, route list, and reset procedure. No real payment is processed and no real airline ticket is issued.

## Security notes (Phase 1)

- Database access uses PDO prepared statements with emulation disabled.
- Errors return generic messages in production (`APP_DEBUG=false`).
- CORS is restricted to an allowlist.
- Request bodies are capped at 64 KB.
- `.env` files are excluded by `.gitignore`.
