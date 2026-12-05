# BHIMS — Penetration Test & Security Assessment Report

**Project:** Barangay Health Information & Management System (BHIMS)  
**Assessment date:** 2026-12-05  
**Assessment type:** Static code review + endpoint exposure analysis (live PHP/MySQL server not available in this environment, so runtime fuzzing was not performed)  
**Reviewer:** Automated security review (OpenCode)  
**Deployment status:** Conditionally ready — see remediation items below

---

## 1. Scope of changes requested

| Request | Status |
|---|---|
| Move staff account creation out of Overview into a separate "Created Accounts" module | Done |
| Overview (`public/index.php`) now shows data analytics of all modules | Done |
| Endpoint test — confirm no API key / secret is exposed | Done (static) |
| Penetration test / security readiness for deployment | Done (static) |

---

## 2. Changes made

### 2.1 New module: `public/modules/created_account/index.php`
Staff account creation + account directory moved here from the Overview. Admin-only (`requireRole(['admin'])`). Includes:
- Input validation (name 1–150 chars, username regex 3–50, email validation, role required, password 12–128 chars)
- Duplicate username/email check
- `password_hash()` (bcrypt/argon2) for password storage
- CSRF protection on every state-changing form
- Audit logging via `logAction()` for CREATE and UPDATE
- Role restriction: administrator accounts cannot be created or modified here

### 2.2 Overview rewritten: `public/index.php`
The Overview is now a real dashboard with live data analytics across all modules:
- Patients (active records)
- Appointments (total, today, waiting, completed)
- Staff (active / total)
- Users (total / active accounts)
- Payroll (records, net pay)
- Financial (income / expense / net)
- Inventory (items, low stock, out of stock)
- Referrals (total / pending)
- Audit Trail (7-day events / total)
- Recent audit activity table

No staff account creation form remains on the Overview.

### 2.3 Legacy `users` module redirected
`public/modules/users/index.php` was a byte-for-byte duplicate of the old Overview. It now issues a `301` redirect to `/modules/created_account/index.php` to preserve any saved links.

### 2.4 Navigation & permissions
- `includes/header.php`: replaced `users` nav item with `created_account` ("Created Accounts"); admin allowed-module list updated to match.
- `config/permissions.php`: admin role now allows `created_account` (was `users`).

### 2.5 `.gitignore` added (was missing)
There was no `.gitignore`, so `.env` (which contains `APP_KEY`, `DB_PASS`, SMTP credentials, etc.) could have been accidentally committed. `.gitignore` now excludes `.env`, `.env.*`, logs, SQL dumps, `vendor/`, `node_modules`, IDE files, and OS files.

---

## 3. API key / secret exposure test

### 3.1 What was tested
Scanned all `.php` files for hardcoded credentials, leaked config values, `phpinfo()`, `var_dump()`, `print_r()`, and direct echo of `$_GET/$_POST/$_REQUEST/$_SERVER`.

### 3.2 Results

| Check | Result |
|---|---|
| Hardcoded `APP_KEY`, `DB_PASS`, `SMTP_APP_PASSWORD`, etc. in source | **None found** — all config is loaded via `getenv()` in `config/config.php` |
| Secrets echoed into HTML/API responses | **None found** |
| `phpinfo()` / `var_dump()` / `print_r()` | **None found** |
| Direct echo of superglobals (reflection/XSS vector) | **None found** |
| `display_errors` in production | **Disabled** (`ini_set('display_errors','0')`) |
| `.env` tracked in git | **No** — `.env` is not in `git ls-files` |
| `config/config.php` tracked in git | **Yes**, but it contains no secrets (only `getenv()` reads) |

### 3.3 API endpoint analysis (`public/api.php`)
- Only one route exists: `GET /api/v1/health`
- Authentication: requires `Authorization: Bearer bhims_live_<key_id>.<secret>` — validated via `ApiAuthenticator::authenticate()` which looks up `api_clients` by `key_id` and `password_verify()`s the secret against a stored hash
- Authorization: scope check (`health:read`)
- Rate limiting: 60 requests/minute per client via `ApiRateLimiter`
- Response: `{ service, version, status, timestamp }` only — **no keys, no credentials, no system info leaked**
- Non-GET methods return `405 METHOD_NOT_ALLOWED`; unknown paths return `404`
- Errors are logged with a request ID, not returned to the client

**Verdict: No API key or secret is exposed by any endpoint.**

### 3.4 Turnstile note
`TURNSTILE_SITE_KEY` is intentionally rendered into the login page (line 66 of `login.php`). This is the **public site key**, which is normal for Cloudflare Turnstile widgets. The `TURNSTILE_SECRET_KEY` is never sent to the browser. This is not an exposure.

---

## 4. Penetration test findings (static code review)

### ✅ Strong security controls observed

| Control | Implementation |
|---|---|
| Authentication | Session-based (`BHIMSSESSID`), `session.use_strict_mode`, `use_only_cookies`, `httponly`, `samesite=Lax`, `secure` in production/HTTPS |
| Passwords | `password_hash()` + `password_verify()`, minimum 12 chars, rehash-on-login when algorithm changes |
| Brute-force protection | Login attempt rate limiting (10 attempts per 15 min per IP + per account), HMAC-salted attempt keys |
| Admin login | OTP via email, rate-limited per-user and system-wide, expires in 10 min, max 5 attempts |
| CSRF | Per-session token, `hash_equals()` comparison, required on all POST state changes |
| SQL injection | All queries use prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) |
| XSS | Output escaped with `htmlspecialchars(ENT_QUOTES \| ENT_SUBSTITUTE, 'UTF-8')` throughout |
| Security headers | CSP, HSTS (production HTTPS), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy` |
| API auth | Bearer token with hashed secret, scope enforcement, per-minute rate limiting, request logging |
| Audit trail | `audit_log` records user, action, module, record, IP, timestamp |
| Fail-closed config | Production refuses to start if `DB_PASS` is weak/empty, `APP_KEY` < 32 chars, or Turnstile/SMTP missing |

### ⚠️ Findings / remediation required before deployment

| # | Severity | Finding | Recommendation |
|---|---|---|---|
| 1 | High | **No live server available to run dynamic tests** (no PHP/MySQL in this environment). | Deploy to a staging environment and run OWASP ZAP / Burp Suite active scans, verify TLS termination, and confirm security headers are present over HTTPS. |
| 2 | Medium | **`.env` contains placeholder values** (`replace-with-a-random-secret...`) and is not yet a real production secret. | Generate a real `APP_KEY` (32+ random chars), strong `DB_PASS`, and configure Turnstile + SMTP before production. Never commit `.env`. |
| 3 | Medium | **`config/config.php` is committed to git.** It contains no secrets itself, but documents defaults that could hint at weak configs. | Keep it tracked (it's safe), but ensure production overrides everything via environment variables. |
| 4 | Low | **`modules/staff/index.php`** relies on HTML `required` only; no server-side validation for staff fields. | Add server-side validation for `first_name`, `last_name`, etc. (prepared statements already protect against SQLi). |
| 5 | Low | **Session cookie `samesite=Lax`** — acceptable, but consider `Strict` for higher-security contexts. | Evaluate `Strict` if CSRF risk tolerance is low; Lax is fine for most apps given CSRF tokens are present. |
| 6 | Informational | **Turnstile bypass in dev:** when `TURNSTILE_SITE_KEY`/`SECRET_KEY` are empty and `APP_ENV !== production`, login skips human verification. | This is intentional for local development. Ensure production always has both keys set (config fails closed otherwise). |

---

## 5. Endpoint test summary (static)

| Endpoint | Method | Auth required | Secrets in response? | Risk |
|---|---|---|---|---|
| `/api/v1/health` | GET | Bearer token (`bhims_live_...`) | No | Low |
| `/api.php` (any other path) | GET | — | Returns 404 | Low |
| `/api.php` | POST/PUT/DELETE | — | Returns 405 | Low |
| `/index.php` (Overview) | GET | Admin session | No (analytics only) | Low |
| `/modules/created_account/index.php` | GET/POST | Admin session + CSRF | No | Low |
| `/login.php` | GET/POST | None (login form) | No (SITE_KEY is public) | Low |
| `/logout.php` | POST | Session + CSRF | No | Low |

**No API key is exposed.** The only credential material (`APP_KEY`, DB password, Turnstile secret, SMTP app password) lives in environment variables and is never returned by any endpoint.

---

## 6. Deployment readiness checklist

Before deploying to production:

- [ ] Set real production values in `.env` (never commit it): `APP_KEY` (32+ random), `DB_PASS`, `DB_HOST`, `DB_NAME`, `DB_USER`, `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`, `SMTP_USERNAME`, `SMTP_APP_PASSWORD`, `SMTP_FROM_EMAIL`
- [ ] Set `APP_ENV=production`
- [ ] Import `database/schema.sql` then run migrations `001`–`006`
- [ ] Create admin via `php database/create_admin.php` with `BHIMS_ADMIN_*` env vars, then remove those vars from the shell
- [ ] Run behind HTTPS/TLS (terminate at trusted proxy or load balancer)
- [ ] Confirm `.env` is NOT in git (now enforced by `.gitignore`)
- [ ] Run dynamic scan (OWASP ZAP / Burp) on a staging copy
- [ ] Verify security headers are present over HTTPS (CSP, HSTS, X-Frame-Options DENY, etc.)
- [ ] Test that API rejects requests without a valid Bearer token
- [ ] Test CSRF rejection on a state-changing POST without a valid token

---

## Conclusion

The BHIMS codebase implements strong defensive controls: prepared statements, CSRF protection, bcrypt password hashing, rate limiting, secure session cookies, comprehensive security headers, fail-closed production config, and an audit trail. **No API keys or secrets are exposed by any endpoint.** The requested restructure (staff account creation moved to a dedicated "Created Accounts" module; Overview now shows all-module analytics) is complete.

The system is **architecturally sound and ready for a staging deployment**. Final production sign-off should await a live dynamic penetration scan (OWASP ZAP/Burp) over HTTPS and the `.env` secret generation listed above.
