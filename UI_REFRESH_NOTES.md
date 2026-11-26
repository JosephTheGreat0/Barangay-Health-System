# BHIMS UI Refresh — handoff notes

This package refreshes the existing native PHP application interface while preserving its current server-side workflows.

## What changed
- Replaced the basic top bar and fixed navigation with a responsive workspace shell.
- Added role-aware navigation using the existing `config/permissions.php`.
- Added a current-page breadcrumb, profile initials, and sign-out control.
- Added a light/dark theme switch. The preference is stored in the current browser's local storage only.
- Added page-local search that filters rows in visible HTML tables in the browser; it does not send search text to the server.
- Redesigned the dashboard using the existing authorized aggregate statistics and role-permitted shortcuts.
- Redesigned the sign-in page.
- Restyled forms, tables, cards, alerts, buttons, and mobile layouts.
- No database schema, Docker configuration, Cloudflare Tunnel configuration, authentication logic, or module POST handlers were intentionally changed.

## Technology clarification
The uploaded source is a native PHP 8.2 + Apache + MySQL application. It is not a Laravel project and does not contain Blade templates or Tailwind. This UI refresh deliberately keeps the existing stack to avoid an unnecessary framework migration.

## Apply / test
1. Back up the current working directory and database first.
2. Extract this project into a separate test directory.
3. Copy your existing `.env` values securely; never share or commit them.
4. Build and run with your existing Docker Compose workflow.
5. Test every role and each module it is allowed to access.
6. Test login, logout, forms, status changes, inventory stock-in/out, payroll approval, and audit entries.
7. Test on desktop and mobile, and verify the Cloudflare Tunnel still routes to the same local application port.

## Important
This is a visual and usability refresh, not a security certification or a production-readiness approval. The README's existing warnings about synthetic data, privacy review, permissions, backups, and security testing still apply. Do not use real patient data until the remaining privacy and security work is completed.
