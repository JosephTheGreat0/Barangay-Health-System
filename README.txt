BHIMS Administrator Employee Account Management Patch

This patch adds an Admin-only User Management page.

Files:
- public/modules/users/index.php
- config/permissions.php
- includes/header.php

Features:
- Admin creates individual employee accounts.
- Admin assigns one of the existing roles in the roles table.
- The existing `bookkeeper` role remains unchanged and is used for finance employees.
- Employee usernames are unique; email addresses are optional and unique when supplied.
- Passwords are hashed with PHP password_hash().
- Admin can change an employee's role or set their account active/disabled.
- Admin accounts and the currently logged-in admin account are protected from changes on this page.
- Actions are recorded using the existing logAction() audit function.
- No database migration is required, based on the supplied users/roles schema.

Install:
1. Back up:
   public/modules/users (if it exists)
   config/permissions.php
   includes/header.php
2. Copy the three included files into the same relative paths in your project.
3. Run:
   docker compose exec app php -l /var/www/app/public/modules/users/index.php
   docker compose exec app php -l /var/www/app/includes/header.php
   docker compose exec app php -l /var/www/app/config/permissions.php
4. Sign in as admin and open:
   http://localhost:8080/modules/users/index.php
   or use the new User Management sidebar link.
5. Create a test employee account with a role such as `bhw` or `bookkeeper`.
6. Sign out and test the employee's login and module restrictions.

Security notes:
- Only the `admin` role can open this page; requireRole(['admin']) is enforced server-side.
- Non-admin roles are not offered in this page's navigation.
- This version creates accounts with status `active`.
- Set a strong initial password (12+ characters) and share it privately.
- Password reset and forced password change at first login are not included.
- This patch does not replace requireModule() checks in the protected modules. Keep those checks in place.
- Existing active sessions are not automatically revoked if an account is disabled; the disabled account cannot start a new login.
- No `docker compose down -v` or database volume deletion is needed.
