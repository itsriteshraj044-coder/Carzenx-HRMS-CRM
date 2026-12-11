# Architecture

## Request flow
`public/index.php` → `app/bootstrap.php` (autoload, .env, timezone, error handler) → HTTPS + security headers → installer gate → session → `Router` (`routes/web.php`) → middleware (auto-CSRF on non-GET, `auth`, `portal:*`, `perm:*`) → controller → `View` (plain PHP templates + layout) or JSON.
The website API (`/api/v1/*`) is routed separately: stateless, bearer-key auth, no session.

## Layers
| Layer | Location | Notes |
|---|---|---|
| Core | `app/Core` | DB (PDO, transactions), Router, Request/Response, Session, Csrf, Auth, Scope (data isolation), Validator, Crypto, Money (bcmath), Files (private storage), Numbering, Settings, Cache, Audit, Notifier, Mailer, RateLimiter, Security headers |
| Services | `app/Services` | Business rules: Attendance, Leave, Payroll, Lead, Loan, Commission, Performance, Announcement, Backup, Cron, Exporter/Importer, Pdf, Migrator, PermissionCatalog |
| Resources | `app/Resources` | Declarative CRUD definitions (38 modules: master data, partners, customers, recruitment, targets, rules…) rendered by `ResourceController` with filters, search, sort, pagination, exports, audit, scope |
| Controllers | `app/Controllers` | Workflow modules (employees, attendance, leave, payroll, leads, loans, documents, follow-ups, tasks, commissions, payouts, expenses, finance, reports, settings, users, roles, audit, API, backups) and `Portal/` for partners |
| Views | `app/Views` | Layouts (`app`, `guest`), generic list/form, module pages, partials |
| Front end | `public/assets` | Tailwind CSS compiled from `resources/css/app.css`; one vanilla `app.js` (AJAX forms, dialogs, slide-overs, Kanban, charts, search, notifications); Chart.js, Lucide and fonts self-hosted |

## Key design decisions
- **No framework / no build on server**: runs on any PHP 8.2 shared host; Composer `vendor/` and compiled assets ship in the package.
- **Server-side authorization everywhere**: route middleware + `Auth::authorize` + `Scope::assert` for records. Hidden buttons are a UX nicety only.
- **Data scope** is a role attribute (own / team / branch / company); partner portals filter by partner id.
- **Configuration over constants**: statutory rates, quotas, workflow stages/transitions, ID formats, commission rules, document requirements and SMTP are data.
- **Immutable history**: payroll rows and commissions store snapshots; corrections are adjustments; audit log has no write routes.
- **CSP-strict UI**: no inline scripts; charts receive JSON via data attributes.
- **Shared-hosting jobs**: one cron entry (`cron/run.php`, file-locked, idempotent jobs) or token-protected URL; notifications via AJAX polling (60 s).

## Extending
- New master-data module: add a class in `app/Resources/Definitions.php` and register its slug in `registry.php` — routes, list, form, detail, export and audit come for free.
- New permission: add it to `PermissionCatalog::MODULES`; it is synchronised on install/migrate.
- New schema change: add `database/migrations/005_*.sql`; Super Admin runs it from Settings → Cron & system.
