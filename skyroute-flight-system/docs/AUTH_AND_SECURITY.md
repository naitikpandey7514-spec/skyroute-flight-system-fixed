# Authentication, Sessions, and Access Control

## Overview

| Concern | Implementation |
|---|---|
| Password storage | `password_hash()` with Argon2id when available, otherwise bcrypt (`PASSWORD_DEFAULT`). Rehashed automatically when the algorithm changes. |
| Password policy | At least 10 characters, upper and lower case, a number, no common passwords, and no part of the email name. Enforced on the server. |
| Sessions | Random 256-bit token in an `HttpOnly` cookie named `skyroute_session`. Only its SHA-256 hash is stored in `user_sessions`. |
| Session lifetime | Idle timeout (default 120 minutes, refreshed on activity) and absolute limit (default 7 days). |
| Session fixation | A new token is issued on every login, and any previous session cookie is revoked. |
| CSRF | A per-session token is returned by login and `/api/auth/me`. The browser keeps it in memory and sends it as `X-CSRF-Token` on every unsafe request. The server rejects mismatches. |
| Origin checks | Unsafe requests from origins outside `CORS_ALLOWED_ORIGINS` are rejected with 403. |
| Brute-force protection | Database-backed fixed-window limits: 10 login attempts per email and 40 per IP every 15 minutes; 5 reset requests per email and 20 per IP every hour. |
| Account enumeration | Login failures return the same message for unknown emails and wrong passwords, with similar timing. Password reset always returns the same success message. |
| Role-based access | Roles are `passenger`, `operations`, and `admin`. Roles are stored server-side and cannot be changed through any profile endpoint. `AuthService::requireRole()` enforces them. |
| Account deactivation | Deactivated accounts cannot log in, and existing sessions stop working on the next request. |
| Audit trail | Registration, login, failed login (hashed email only), logout, password change, and reset events are written to `audit_logs`. |

## Cookie settings

| Setting | Development | Production |
|---|---|---|
| `HttpOnly` | yes | yes |
| `Secure` | `SESSION_SECURE=false` (HTTP) | `SESSION_SECURE=true` (HTTPS) |
| `SameSite` | `Lax` | `Lax` if the frontend and API share a site (for example `app.example.com` and `api.example.com`). Use `None` only if they are on different sites, which also requires `Secure`. |
| `Path` | `/` | `/` |

## Password reset flow

1. `POST /api/auth/forgot-password` creates a 256-bit token, stores its hash with a 30-minute expiry, and sends a reset link through the mailer.
2. The link opens `FRONTEND_URL/reset-password?token=...`.
3. `POST /api/auth/reset-password` consumes the token atomically (single use), updates the password, and signs the user out of every device.

Tokens are never logged. Only the hash is stored.

**Demo limitation:** no mail provider is configured, so messages are written to `mail_outbox` with status `simulated`. To read a reset link during development:

```sql
SELECT to_address, subject, body, created_at FROM mail_outbox ORDER BY created_at DESC LIMIT 5;
```

To go live, implement `SkyRoute\Services\Mailer` for your provider, bind it in `AuthService`, and set the provider's credentials as environment variables.

## Creating the first administrator

No default admin password exists. Create one from the command line:

```bash
cd backend
SKYROUTE_ADMIN_PASSWORD='a-strong-password' php bin/create_admin.php --email=ops@your-domain.example --name="Ops Admin"
```

Omit the environment variable to be prompted with hidden input. Passwords must pass the same policy as registration. Use a real, controlled email address. Do not use demo credentials in production.

## Endpoints added in Phase 3

See `docs/API_DOCUMENTATION.md` for request and response details.

| Endpoint | Auth | CSRF |
|---|---|---|
| `GET /api/auth/me` | session | not required |
| `POST /api/auth/register` | public | not required (no session yet) |
| `POST /api/auth/login` | public | not required (no session yet) |
| `POST /api/auth/logout` | session | required |
| `POST /api/auth/forgot-password` | public | not required |
| `POST /api/auth/reset-password` | public (token) | not required |
| `GET /api/profile` | session | not required |
| `PUT /api/profile` | session | required |
| `POST /api/profile/password` | session | required |
| `GET /api/profile/passengers` | session | not required |
| `POST /api/profile/passengers` | session | required |
| `DELETE /api/profile/passengers/{id}` | session (owner only) | required |

Login and registration are not protected by CSRF tokens because no session exists yet. They are protected by the Origin check, the SameSite cookie policy, and rate limiting.

## Data minimisation

- Passport numbers are not stored in saved passengers. They will be collected per booking only when the itinerary requires them (Phase 5).
- Password hashes are never selected into API responses. `AuthService::publicUser()` is an allowlist.
- Audit metadata contains hashed identifiers and actions, never passwords, tokens, or raw emails of failed attempts.

## Known limitations (to address later)

- Email verification is optional and not yet enforced. The `email_verified_at` column exists for Phase 11.
- Two-factor authentication is not implemented.
- Session listing ("manage devices") is not yet exposed. Password change signs out other sessions.
- Rate limits count per database row and are reset only by window expiry; they are not cleaned up automatically.
