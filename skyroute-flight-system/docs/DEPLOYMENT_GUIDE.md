# Deployment Guide

This guide describes one reasonable production layout. It has not been run end to end in this build, so treat the first deployment as a rehearsal: deploy to a staging environment, run every smoke test, then promote.

## Architecture

| Part | Suggested host | Notes |
|---|---|---|
| Frontend (static React build) | Vercel | Built with `npm run build`, served from `dist/`. `frontend/vercel.json` handles single-page routing and security headers. |
| API (PHP 8.2) | Any PHP host with Apache or nginx and PHP-FPM | Document root must be `backend/public`. |
| Database | Managed PostgreSQL 14 or later (for example Neon, Supabase, Render, or RDS) | Requires TLS (`DB_SSLMODE=require`). |
| Scheduled jobs | The API host's cron, or the platform's scheduler | Holds, refunds, and the optional refund sweep. |

Pick two hostnames on the same registrable domain, such as `app.example.com` for the frontend and `api.example.com` for the API. With that layout, `SESSION_SAMESITE=Lax` works. If the two sites are on different domains, you must use `SESSION_SAMESITE=None`, which requires HTTPS and makes cross-site request forgery protection depend more heavily on the CSRF token and the origin check.

## 1. Provision the database

1. Create a database and a least-privilege application role. Do not use the owner role for the application.

   ```sql
   CREATE ROLE skyroute_app WITH LOGIN PASSWORD '<long random password>';
   CREATE DATABASE skyroute OWNER skyroute_app;
   ```

2. Keep the owner role for migrations if your provider separates them. Run migrations with the owner role and run the application with `skyroute_app`.
3. Enable automated backups and point-in-time recovery. Test a restore before go-live.
4. Restrict network access to the API host's address range where the provider allows it.

## 2. Deploy the API

1. Upload `backend/` (without `.env` and without `storage/`) to the server. Upload `database/` next to it, because the migration runner reads `../database`.
2. Point the web root to `backend/public`. Keep `backend/src`, `backend/config`, `backend/bin`, and `backend/storage` outside it.
3. Enable PHP 8.2 or later with the `pdo`, `pdo_pgsql`, `json`, and `curl` extensions. `curl` is needed only for the AI provider.
4. Create `backend/storage/attachments` and make it writable by the PHP user but not readable by others (`chmod 700`). Support attachments are stored there.
5. Create `backend/.env` from `.env.example` with production values (see the table below). Set the file to mode `600` and keep it out of version control.
6. Run the checks:

   ```bash
   cd backend
   php bin/check_config.php          # must report no blocking problems
   php bin/migrate.php --seed        # migrations 001 to 010 and the seed data
   php bin/verify_seed.php
   SKYROUTE_ADMIN_PASSWORD='...' php bin/create_admin.php --email=ops@your-domain.example --name="Ops Admin"
   ```

   Seed data is demo data. If you do not want demo flights in production, remove `003` to `005` from the seeder run, or keep them and clearly label the environment.
7. Confirm HTTPS works and `GET /api/health` returns `ok`.

### Production environment (API)

| Variable | Production value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://api.your-domain.example` |
| `FRONTEND_URL` | `https://app.your-domain.example` |
| `APP_KEY` | 32 or more random characters (`openssl rand -hex 32`). Changing it invalidates existing verification codes. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | From the managed database. |
| `DB_SSLMODE` | `require` (or `verify-full` with the provider's CA) |
| `CORS_ALLOWED_ORIGINS` | `https://app.your-domain.example` only |
| `SESSION_SECURE` | `true` |
| `SESSION_SAMESITE` | `Lax` (same site) or `None` (different sites) |
| `SESSION_IDLE_MINUTES` / `SESSION_ABSOLUTE_DAYS` | `120` / `7` (adjust to policy) |
| `BOOKING_HOLD_MINUTES` | `15` |
| `REFUND_DELAY_SECONDS` | `60` (demo) |
| `AI_PROVIDER` | `none`, or `anthropic` with `AI_API_KEY` |

### Scheduled jobs

```cron
* * * * * cd /var/www/skyroute/backend && php bin/release_expired_holds.php >> storage/logs/holds.log 2>&1
* * * * * cd /var/www/skyroute/backend && php bin/process_refunds.php >> storage/logs/refunds.log 2>&1
```

Both scripts are safe to run repeatedly. Requests also run the same sweeps.

### Web server notes

- Apache: `public/.htaccess` routes requests to `index.php`. Enable `mod_rewrite` and `AllowOverride All` for the document root.
- nginx: send every request that is not a file to `index.php` through PHP-FPM, and do not expose `.env`, `storage/`, or `bin/`.
- Use TLS 1.2 or later, and redirect HTTP to HTTPS.

## 3. Deploy the frontend (Vercel)

1. Import the repository and set the root directory to `frontend`.
2. Build command: `npm run build`. Output directory: `dist`. Install command: `npm ci`.
3. Environment variable (build time, not secret): `VITE_API_BASE_URL=https://api.your-domain.example`.
4. Deploy, then confirm the homepage loads and that the browser's network tab shows calls to the API with no CORS errors.
5. Use a custom domain and point the API's `FRONTEND_URL` and `CORS_ALLOWED_ORIGINS` at it.

Never put API keys, database credentials, or `AI_API_KEY` in any `VITE_` variable. `bin/check_config.php` checks the frontend env files for this.

## 4. Verification after deploy

Run these against the production API with a test account you control:

```bash
BASE_URL=https://api.your-domain.example tests/auth_smoke.sh
BASE_URL=https://api.your-domain.example SEARCH_DATE=<a date in the demo window> tests/flight_search_smoke.sh
```

Then check manually: sign in, book a flight, pay with the demo method, download the e-ticket, open a support request, and confirm the admin portal refuses a passenger account.

## 5. Operations

- **Logs:** PHP error log and `storage/logs/`. Errors are logged with a short message; the browser receives a generic message when `APP_DEBUG=false`.
- **Monitoring:** alert on `/api/health` failures, 5xx rates, and the scheduled jobs not running.
- **Backups:** database backups as above. Back up `storage/attachments` if support attachments matter to you.
- **Rollback:** keep the previous release directory. Migrations are forward-only, so roll back code only if the schema is compatible, or restore the database from backup.
- **Secrets rotation:** rotate `APP_KEY` only with a plan for reissuing verification codes. Rotate DB and AI keys by updating `.env` and reloading PHP-FPM.

## 6. Before real customers

This build is an academic demonstration. Real use also needs the items listed in `docs/SECURITY_REVIEW.md` marked as open, a real payment provider with its own review, licensed destination imagery, a qualified review of crew-duty rules, and terms and privacy documents reviewed by counsel.
