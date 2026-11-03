# BHIMS administrator email OTP setup

## What changed
- Administrator accounts (role `admin`) must complete email OTP after password + Turnstile verification.
- OTP is six digits, stored only as a password hash, expires after 10 minutes, and permits at most five verification attempts.
- After successful administrator login, BHIMS emails that administrator a sign-in notification.
- Non-administrator login flow remains password + Turnstile.
- Failed CAPTCHA, failed password, OTP events, and successful logins are written to the audit log.

## Existing database upgrade
1. Back up the database first.
2. Run the migration exactly once: `database/migrations/003_admin_email_otp.sql`.
3. Assign a unique, working email to every administrator account. Example (replace values):
   `UPDATE users SET email='admin@example.com' WHERE username='admin1';`
4. Do not deploy admin OTP until every admin has a valid email.

For a brand-new database, `database/schema.sql` already includes the email and OTP table.

## Gmail SMTP setup
1. Use a dedicated Gmail account for BHIMS notifications.
2. Enable 2-Step Verification on that Google account.
3. Create a Google App Password (Google Account → Security → 2-Step Verification → App passwords). Google may restrict this option for some account types.
4. Put the 16-character App Password in `.env` as `SMTP_APP_PASSWORD`. Do not use the normal Gmail password.
5. Set `SMTP_USERNAME` and `SMTP_FROM_EMAIL` to the Gmail address. Keep `.env` out of source control and never share the App Password.

Required production environment variables:
```env
APP_ENV=production
SMTP_HOST=smtp.gmail.com
SMTP_PORT=587
SMTP_USERNAME=your-bhims-gmail@gmail.com
SMTP_APP_PASSWORD=your-google-app-password
SMTP_FROM_EMAIL=your-bhims-gmail@gmail.com
SMTP_FROM_NAME=BHIMS Security
```
Keep your existing `APP_KEY`, database credentials, and Turnstile keys.

## Build and deploy
From the folder containing `docker-compose.yml`:
```bash
docker compose build app
docker compose up -d app
```
The Docker build installs PHPMailer through Composer. The database migration must be run separately; do not delete the MySQL volume.

## Add a new administrator
Use the existing CLI script, now requiring a unique email address as well:
```sh
read -r -p "New admin username: " BHIMS_ADMIN_USERNAME
read -r -p "Full name: " BHIMS_ADMIN_NAME
read -r -p "Admin email: " BHIMS_ADMIN_EMAIL
read -r -s -p "Password (14+ characters): " BHIMS_ADMIN_PASSWORD; echo
export BHIMS_ADMIN_USERNAME BHIMS_ADMIN_NAME BHIMS_ADMIN_EMAIL BHIMS_ADMIN_PASSWORD
php /var/www/app/database/create_admin.php
unset BHIMS_ADMIN_USERNAME BHIMS_ADMIN_NAME BHIMS_ADMIN_EMAIL BHIMS_ADMIN_PASSWORD
```
Each administrator should use their own individual email inbox.

## Verification checklist
- Test a non-admin account: it should not be asked for email OTP.
- Test an admin account: correct password + Turnstile should send OTP; no session should be authenticated until OTP succeeds.
- Test incorrect, expired, and reused OTPs.
- Test successful login notification delivery.
- Test mail server outage: administrator login must fail closed, not bypass OTP.
- Check Audit Trail for `ADMIN_OTP_SENT`, `ADMIN_OTP_FAILED`, `LOGIN`, and email delivery failure events.

This package has not been tested against your live Gmail account, production database, or Cloudflare Tunnel. Test in a staging copy before production deployment.

## OTP email sending limits

The application enforces these limits before sending an administrator OTP:

- 60-second cooldown per administrator account.
- Maximum 5 OTP email send attempts per administrator in a rolling hour.
- Maximum 20 OTP email send attempts across the whole BHIMS installation in a rolling hour.
- Failed delivery attempts count toward the limits to avoid repeated provider retries.
- Send-event records older than 7 days are cleaned during OTP requests.

Run `database/migrations/004_admin_otp_send_limits.sql` exactly once after migration 003. The login page displays a wait-and-retry message when a limit is reached. These are application safeguards; Gmail has its own separate sending limits and abuse controls.
