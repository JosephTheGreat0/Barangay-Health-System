# BHIMS — Barangay Health Information & Management System

BHIMS is a PHP 8.2 / Apache / MySQL application packaged for local development with Docker Compose.

## Important deployment status

**This repository is a hardened PHP/MySQL baseline, not yet a Cloudflare Workers application.**
Cloudflare Workers does not run this PHP/Apache Docker container as-is. A separate port to Workers + D1 is required before it can be deployed on that architecture.

Do not use real patient or payroll information in this build. It is for development with synthetic data until the remaining privacy, access-control, operational, and security work is completed.

## Security changes in this revision

- CSRF tokens on POST forms and server-side validation of POST requests.
- State-changing patient deletion, appointment/referral status changes, payroll approval, and logout use POST.
- Session ID regeneration after login; strict session mode and HttpOnly/SameSite cookies.
- Persistent login throttling keyed by client IP and account name.
- Cloudflare Turnstile CAPTCHA with mandatory server-side Siteverify validation before password authentication.
- Turnstile verification fails closed on missing/invalid tokens, network errors, or missing cURL support.
- Optional Turnstile hostname allowlist and CSP allowances limited to Cloudflare challenge origins.
- Password hash rehashing when PHP's default password algorithm changes.
- Production configuration rejects empty/known weak database passwords and missing APP_KEY.
- Security response headers and production error-display suppression.
- Payroll approval and inventory stock movement use database transactions.
- Inventory stock-out rejects negative stock.
- Patient list no longer displays contact number or PhilHealth number; patient removal is an archive action, not a hard delete.
- Patient registration validates required fields, allowed sex values, date format, and database field lengths.
- Patient name is omitted from audit detail text.
- New databases do not receive a publicly known default administrator account.

## Requirements

- Docker Engine and Docker Compose plugin.
- PHP 8.2+ for direct CLI checks (the container uses PHP 8.2).
- MySQL 8.0.

## Local development setup

1. Copy `.env.example` to `.env`.
2. Replace every placeholder with unique random values. Do not commit `.env`.
3. Start the containers:

   ```bash
   docker compose up -d --build
   ```

4. Create the first administrator from the application container (CLI only):

   ```bash
   docker compose exec -e BHIMS_ADMIN_USERNAME=admin1 \
     -e BHIMS_ADMIN_NAME="System Administrator" \
     -e BHIMS_ADMIN_PASSWORD="Use-A-Unique-Long-Password-Here" \
     app php /var/www/app/database/create_admin.php
   ```

   Use a unique password manager-generated password, and do not reuse the example above. Avoid putting real credentials into shell history on shared machines; use a secure secret-injection method for production.

5. Open `http://localhost:8080` for local development only. The container port is bound to loopback so it is not directly exposed to the public network.

For an existing database, apply `database/migrations/001_security_hardening.sql` before using the new login throttling code. Existing known default administrator accounts must be disabled or have their password reset before any deployment.

## Cloudflare Turnstile setup

1. In the Cloudflare dashboard, open **Turnstile** and create a widget for the exact hostname used by BHIMS (for example, `bhims.example.com`). For local development, use Cloudflare's published test keys or a separate development widget.
2. Copy the **site key** and **secret key**. The site key is public and rendered in the login page; the secret key must remain server-side.
3. Add both values to the `.env` file used by Docker Compose:

   ```dotenv
   TURNSTILE_SITE_KEY=your_public_site_key
   TURNSTILE_SECRET_KEY=your_secret_key
   TURNSTILE_ALLOWED_HOSTNAMES=bhims.example.com
   ```

   Set the hostname to the exact hostname returned by Turnstile. For multiple hostnames, separate them with commas. Leave the allowlist empty only if you intentionally do not want this additional hostname check.
4. Rebuild the app so the new PHP cURL extension and environment variables are applied:

   ```bash
   docker compose up -d --build app
   ```
5. Open the login page and confirm the Turnstile widget appears. Test a successful verification and an intentionally failed/expired challenge.
6. In production, set `APP_ENV=production`. Production startup rejects missing Turnstile keys. Never put the secret key in HTML, JavaScript, source control, or screenshots.

For local development only, blank Turnstile keys hide the widget and allow the local login flow to be tested. Do not expose that configuration publicly. Production fails closed when keys are absent.

## Configuration

- `APP_ENV=development` for local work.
- Set `APP_ENV=production` only behind HTTPS.
- Set a unique `APP_KEY` of at least 32 characters.
- Set `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` in production; keep the secret key private.
- Optionally set `TURNSTILE_ALLOWED_HOSTNAMES` to a comma-separated exact hostname allowlist.
- Set strong unique `DB_PASS` and `DB_ROOT_PASS` values.
- Keep `.env` out of version control and container build context.

## Remaining work before real deployment

1. Complete a least-privilege permission matrix, including record-level patient access.
2. Build administrator-managed user provisioning, disabling, and password-reset workflows.
3. Add field-level protection for sensitive health identifiers and define lawful purposes/retention.
4. Review all input validation, output encoding, and error paths across every module.
5. Add consultation records UI and test clinical workflows.
6. Add audit-log integrity controls, export governance, and retention policy.
7. Add automated encrypted backups and perform restore drills.
8. Perform dynamic security testing and an independent penetration test.
9. Complete the Cloudflare Workers + D1 rewrite and test it separately. MySQL SQL syntax and PHP behavior must not be assumed compatible with D1/Workers.

## Data protection warning

BHIMS processes sensitive personal information and health information. Before using actual residents' data, the responsible organization must complete the applicable privacy impact assessment, establish lawful processing and access policies, implement retention and breach-response procedures, and obtain appropriate legal/privacy review under Philippine law. This software revision is not a compliance certification.

## API integration middleware (v1)

BHIMS now includes a centralized, versioned API entry point at `/api/v1`, with bearer-token authentication, scope checks, per-client rate limiting, request IDs, and metadata-only request logging. The only enabled endpoint in this initial foundation is `GET /api/v1/health`; no patient or clinical data is exposed.

For database setup, credential creation, testing, and safe extension guidance, see [`docs/API_INTEGRATION.md`](docs/API_INTEGRATION.md). Apply migration `database/migrations/005_api_integration_middleware.sql` before creating API clients.
