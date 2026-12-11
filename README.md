# Carzenx Business Suite

HRMS + CRM for **Carzenx Pvt. Ltd.** (car loans, DSA distribution, lending partners, dealers and RTO services).
PHP 8.2+ · MySQL/MariaDB · PDO · Tailwind CSS (pre-compiled) · vanilla JS · Chart.js · Lucide · PHPMailer · Dompdf · PhpSpreadsheet.
Runs on standard Hostinger shared hosting: no Node, Docker, Redis, SSH or background workers required in production.

## What's inside

| Area | Modules |
|---|---|
| Core | Installer wizard, login + email OTP, password reset, session management, RBAC (14 roles, ~150 permissions, custom roles), branch/team/own data scoping, audit log, notifications, global search, settings |
| HRMS | Organisation (branches, departments, designations, holidays), employees (profile, documents, onboarding, timeline, lifecycle), attendance (GPS/geofence optional, corrections), shifts & rotation, leave (balances, accrual, carry-forward), payroll (configurable PF/ESI/PT, LOP, adjustments, advances, payslips, bank file), recruitment & HR letters, performance (KPIs auto-calculated from CRM, reviews, goals, PIPs, leaderboard), self-service, HR helpdesk |
| CRM | Leads (table + Kanban, import, dedupe, merge, round-robin), customers (360°), loan products, applications with configurable workflow, bank submissions with lender confirmation, secure documents, follow-ups (calendar), lender comparison, RTO services, communication templates |
| Partners | Banks/NBFCs, DSA partners, dealers, distributors, DSA & dealer portals |
| Finance | Commission rules (fixed/percent/slab, effective dates), commission engine with rule snapshots, receipts, adjustments/reversals (maker-checker), payouts with duplicate protection, expenses (2-level approval), finance dashboard, reconciliation |
| Integrations | Website lead API (hashed keys, rate limits, logs), 27 exportable reports (Excel/CSV/PDF/print), backups, cron |

## Directory layout

```
app/            Core framework, Controllers, Services, Resources (declarative CRUD), Views, Helpers
config/         app, database, mail, navigation
routes/         web.php, api.php
database/       migrations/*.sql, database.sql (combined), seeders/
public/         index.php (only entry point), .htaccess, assets/ (compiled CSS/JS, fonts, vendor)
storage/        private uploads, logs, cache, backups (all deny-all)
cron/run.php    scheduler entry point
tests/          unit + static checks + end-to-end suite
docs/           manuals, API, security, backup, ER diagram, testing report
```

## Quick start (local)

```bash
composer install            # PHP dependencies (production package already includes vendor/)
npm install && npm run build  # only if you change CSS/JS (compiled assets are committed)
php -S localhost:8000 -t public
# open http://localhost:8000/install and follow the wizard (needs an empty MySQL database)
```

Optional demo data (local only, `APP_ENV=local`): `php database/seeders/demo.php`.

## Tests

```bash
php tests/run.php              # unit tests (no DB)
php tests/check_routes.php     # every route/view resolves
php tests/check_schema.php     # code ↔ schema consistency
php tests/check_resources.php  # resource fields ↔ columns
TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=czx_test TEST_DB_USER=root TEST_DB_PASS=… php tests/e2e.php   # full business flow on an EMPTY test DB
```

## Deployment

See **DEPLOYMENT.md**. Build the upload package with `php scripts/package.php` (needs PHP zip) — or use the pre-built ZIP in `dist/`.

## Documentation

`docs/ADMIN_MANUAL.md`, `docs/USER_MANUAL.md`, `docs/API.md`, `docs/SECURITY_CHECKLIST.md`, `docs/BACKUP_AND_RESTORE.md`, `docs/ER_DIAGRAM.md`, `docs/ARCHITECTURE.md`, `docs/TESTING_REPORT.md`, `DEVELOPMENT_PROGRESS.md`.

## Important notes

- Statutory rates (PF/ESI/PT/TDS), leave quotas, interest ranges and commission rates are **not** hard-coded: HR/Accounts enter verified values with effective dates.
- Indicative lender criteria are never presented as approvals. Sanction/disbursement is recorded only from verified lender confirmations by authorised users.
- WhatsApp actions open click-to-chat links; there is no automated WhatsApp API integration.
- RTO module tracks internal service work; it does not integrate with government systems.
- The finance dashboard is a management view, not statutory accounting software.
