# Security Review

This is a self-review of the code as delivered. It is not an independent penetration test. Items are marked **Fixed** (addressed in code), **Mitigated** (reduced, with a remaining limit), or **Open** (not addressed; must be handled before real use).

## Review scope and method

- Reviewed: all PHP controllers, services, and repositories; the React pages and components; configuration; deployment files.
- Searched for: unsafe HTML rendering, SQL built from variables, hard-coded secrets, and secrets in frontend build variables.
- Results of the search: no `dangerouslySetInnerHTML` or `innerHTML` in the frontend. One map helper built HTML from strings and now escapes its input. All SQL built from variables uses integers that come from the database or were cast to integers. No secrets are in the frontend environment files.

## Findings

| Area | Control | Status |
|---|---|---|
| Passwords | Argon2id (or bcrypt fallback), policy checks, rehash on algorithm change | Fixed |
| Login enumeration | Same message and similar timing for unknown and wrong credentials | Fixed |
| Brute force | Per-email and per-IP limits on login, reset, account creation, and AI chat | Mitigated: limits are per IP, so a large botnet can still spread attempts. Add a WAF or CAPTCHA for production. |
| Sessions | Random 256-bit token, hashed at rest, HttpOnly, Secure in production, idle and absolute expiry, rotated on login | Fixed |
| Session fixation | New token on login, old one revoked | Fixed |
| CSRF | Per-session token on every unsafe request; Origin allowlist | Fixed |
| CORS | Explicit allowlist, no wildcard, credentials only for listed origins | Fixed |
| Authorization | Role checks in every admin handler; ownership checks on bookings, tickets, plans, attachments, notifications, refunds | Fixed |
| IDOR | Other users' resources return 404, so ids cannot be probed | Fixed |
| Role escalation | Roles can't be set from profile endpoints; admin role change needs the admin's password; admins can't change their own role | Fixed |
| Dual control | A second administrator does not approve role changes | Open |
| SQL injection | PDO prepared statements; emulation disabled; LIKE wildcards escaped | Fixed |
| XSS (frontend) | React escapes output; no raw HTML rendering; map labels escaped | Fixed |
| XSS (stored, support messages) | Messages stored as text and rendered as text | Fixed |
| Upload validation | Type from file signature; 2 MB limit; random storage name outside web root; `nosniff` and attachment disposition on download | Fixed |
| Malware scanning | Uploaded files are not scanned | Open |
| Clickjacking | `X-Frame-Options: DENY` on API and Vercel | Fixed |
| Transport | HSTS sent when secure cookies are configured; HTTPS required by configuration checks | Fixed (configuration) |
| Error handling | Generic 500 message unless debug is on; stack traces only in logs | Fixed |
| Secrets in code | None; `.env` excluded from version control; `bin/check_config.php` checks production values | Fixed |
| Secrets in browser | AI key and DB credentials are server-only; the frontend build check fails on secret-named `VITE_` variables | Fixed |
| AI prompt injection | Client system messages dropped; user text treated as data; the assistant has no tools and cannot act | Mitigated: the model could still be induced to give wrong answers. Output is text only and never executed. |
| AI data exposure | The model receives only the signed-in user's booking facts; no passport or contact data | Fixed |
| Card data | Card numbers are checked and discarded; only brand and last four digits stored; card numbers in chat are refused | Fixed |
| Passport data | Only the last four characters and expiry date stored | Fixed |
| PCI scope | The demo never handles real card data. A real gateway would need hosted fields and a PCI assessment. | Open (before real payments) |
| Audit log | Records admin and security events without passwords or tokens | Fixed |
| Audit log integrity | Stored in the same database; not tamper-evident | Open |
| Rate limits storage | Stored in PostgreSQL; expired rows are not purged | Open (minor): add a cleanup job |
| Dependency vulnerabilities | Not audited in this build; run `composer audit` and `npm audit` in CI | Open |
| Email verification | Column exists; not enforced | Open |
| Two-factor authentication | Not implemented | Open |
| Password reset tokens | Single use, 30-minute expiry, hashed | Fixed |
| Account lockout | Rate limits rather than lockout | Mitigated |
| Denial of service | Request body capped at 64 KB; attachment and chat limits | Mitigated: no CDN or WAF configured |
| Booking races | Row locks and partial unique indexes prevent double-booked seats | Fixed (verify with the concurrency test) |
| Idempotency | Keys on bookings, payments, and support creates | Fixed |
| Business logic in the browser | Prices, refunds, and roles are calculated and checked on the server | Fixed |
| Personal data retention | No retention policy or deletion workflow | Open |
| Privacy and terms | Placeholder pages; not reviewed | Open |

## Recommended before production

1. Engage an independent security review and a penetration test.
2. Enable dual control for role changes and refunds above a threshold.
3. Add malware scanning to attachment uploads.
4. Add email verification, and consider two-factor authentication for staff accounts.
5. Run dependency audits in CI and keep dependencies current.
6. Put the API behind a WAF with bot protection.
7. Write a data retention and deletion policy, and build deletion for user requests.
8. Replace the audit table's integrity model with append-only storage or hash chaining if you need tamper evidence.
