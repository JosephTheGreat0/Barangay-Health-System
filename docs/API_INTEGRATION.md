# BHIMS API Integration Middleware (v1)

This is a first, deliberately narrow API foundation for future integrations. It does **not** expose patient, consultation, referral, payroll, inventory, or financial records yet. Those endpoints must be designed with explicit authorization, consent/legal basis, minimum-necessary fields, and privacy review before activation.

## Architecture

`External system -> /api/v1/* -> API router -> authentication -> scope authorization -> rate limiter -> controller/service -> BHIMS database`

Middleware responsibilities:
- Bearer-token authentication. Only a password hash of each token secret is stored in MySQL.
- Scope authorization. A client receives only explicitly granted scopes.
- Per-client rate limiting (60 requests/minute by default).
- Request IDs and metadata-only request logs. Do not log request bodies, tokens, patient identifiers, or clinical information.
- Consistent JSON error responses and generic server errors.

## Enable on an existing database

1. Back up the database.
2. Apply `database/migrations/005_api_integration_middleware.sql` once:

   ```bash
   docker compose exec -T db sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' < database/migrations/005_api_integration_middleware.sql
   ```

   If shell quoting/environment expansion differs in your terminal, run the SQL through MySQL Workbench or the container's MySQL client using your configured credentials.
3. Rebuild/restart the app so the new API files are deployed:

   ```bash
   docker compose up -d --build app
   ```

## Create a separate integration credential

Run from the project folder:

```bash
docker compose exec -e BHIMS_API_CLIENT_NAME="Integration Test Client" -e BHIMS_API_CLIENT_SCOPES="health:read" app php /var/www/app/scripts/create_api_client.php
```

Copy the token shown exactly once and store it in the external integration's secret store/environment. Never put it in browser JavaScript, HTML, Git, screenshots, or a shared document. Revoke a compromised key by setting its `api_clients.status` to `revoked` in a controlled database administration session.

## Test the first endpoint

```bash
curl -i https://YOUR-BHIMS-HOST/api/v1/health \
  -H "Authorization: Bearer YOUR_ISSUED_TOKEN"
```

Expected response is a small service-status object. The endpoint is intentionally non-sensitive and requires `health:read`.

## Add a future integration safely

1. Define the use case, data owner, legal basis/consent, and minimum fields.
2. Define a narrow scope (for example `referrals:read`) and add it to the scope allowlist in `scripts/create_api_client.php` only after its endpoint exists.
3. Implement a controller and service; keep SQL and external-provider logic out of the router/middleware.
4. Validate every input, use prepared SQL statements, enforce role/data ownership rules, and return only necessary fields.
5. Add tests for valid/invalid tokens, missing scopes, rate limits, malformed input, and provider outages.
6. Document the contract and version changes under `/api/v1`.

## Production cautions

- Keep the API behind HTTPS and Cloudflare Tunnel; do not publish the MySQL port.
- Use a distinct token per external system, least-privilege scopes, rotation/revocation, and a secret manager.
- Consider IP allowlisting or mTLS for fixed server-to-server partners.
- Add alerting/retention policies for request logs and rate-limit rows.
- This foundation is not a certification of compliance with the Philippine Data Privacy Act or healthcare-sector requirements. Obtain the barangay/LGU data-protection officer's review before transmitting personal or health data.
