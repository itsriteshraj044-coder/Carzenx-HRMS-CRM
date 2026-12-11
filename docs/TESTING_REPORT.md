# Testing Report

Date: 2026-12-09 · Environment: Windows 11, PHP 8.3.37 CLI (no `zip` extension), no MySQL/MariaDB server available.

## Executed and passing
| Suite | Command | Result |
|---|---|---|
| PHP syntax (all 130+ files) | `php -l` on every file | **0 errors** |
| Unit tests | `php tests/run.php` | **44 passed, 0 failed** — money/bcmath, validators (mobile, PAN, IFSC, GSTIN, vehicle reg, dates, money), AES-GCM crypto + tamper detection, router params & CSRF rejection, migration parsing (statement counts, InnoDB/utf8mb4, no FLOAT money), CSV formula-injection guard, PDF rendering (Dompdf), EMI maths, night-shift window, geofence distance, weekly offs, permission catalogue consistency (roles, routes, `can()` calls, resources) |
| Route integrity | `php tests/check_routes.php` | **574 routes, 64 view references, 0 problems** (no missing controller methods or templates, no duplicate routes) |
| Schema consistency | `php tests/check_schema.php` | **121 tables, 1,237 table/column references, 0 problems** (every table in SQL and every column written by `DB::insert/update` exists) |
| Resource definitions | `php tests/check_resources.php` | **419 fields, 0 problems** (all map to real columns; encrypted fields have `_enc`/`_last4`) |
| HTTP smoke test (PHP built-in server) | manual `curl` | `/` → 302 `/install`; installer renders (200) and generates one-time setup code; wrong code rejected; POST without CSRF → **419**; CSP, X-Frame-Options, nosniff, Referrer-Policy headers present; compiled CSS/JS/fonts/logo served |

Bugs found and fixed by these checks: missing `performance.delete` permission (resource delete buttons could never authorise); test-email action exited before sending; payroll controller method/helper name clash; lead import "leave unassigned" not bypassing round-robin; letter title operator precedence; leaderboard rank numbering; birthday/anniversary window across the year end; undefined constant in finance view; follow-up "Complete" slide-over URL; reimbursements not marked paid via payroll.

## Database & HTTP testing (isolated MariaDB 11.4, port 3307, localhost only)
| Test | Result |
|---|---|
| `tests/e2e.php` on an empty DB (install, RBAC, attendance, correction, leave, payroll + payslip, leads, isolation, conversion, lender sanction/disbursal, commissions, payouts, expenses, API, audit, backup) | **17 passed, 0 failed** (run twice, incl. on a freshly reset DB) |
| Web installer over HTTP (setup code → requirements → install → lock → redirect to login) | **Pass** after 2 fixes (see below); also verified re-running on an already-migrated DB (phpMyAdmin path) |
| `tests/crawl.php` as Super Admin, empty system | **226 pages, 0 errors** |
| Crawl with real data incl. all discovered detail pages | Super Admin **475 pages, 0 errors**; Branch manager 307, Sales exec 283, Accounts 249, Other-branch exec 259 — **0 errors** (403 where expected) |
| Cross-branch isolation | Other-branch user gets 404 on Mumbai loan; leak found & fixed (see below) |
| DSA partner portal | Portal pages load; other partners' leads/applications → 404; all staff pages → 403; lead submission works |
| Website lead API over HTTP | 401 no key · 422 bad mobile · 422 no consent · 201 created (carzenx.in field names mapped, ₹8,00,000 parsed, UTM saved, auto-assigned) · 200 idempotent retry · 429 rate limit · requests logged |

Bugs found by DB/HTTP testing and fixed: installer wizard 500 (mangled class name); installer timeout at PHP's 30 s limit (time limit raised for install, seeding wrapped in one transaction — install now < 1 s); **data leak: bank detail page "Recent submissions" and DSA/dealer tabs showed other branches' applications — now scoped**; two self-service pages 404'd for users without an employee profile (now redirect with a message).

## Still not done
| Area | Status |
|---|---|
| Visual / responsive check at 320–1440 px | **Not performed** — Chrome automation extension not connected. Layout is mobile-first (drawer, bottom bar, card lists below `md`, scrollable Kanban with "Move to") but needs a manual look. |
| Excel (.xlsx) | Local PHP lacks `zip` → CSV fallback used locally; Hostinger has `zip`. |
| SMTP / OTP / reset emails | Need real SMTP credentials. |
| Load / concurrency testing | Locks and unique keys in place; not load-tested. |

## Recommended acceptance test after deployment
Follow DEPLOYMENT.md §14, run `tests/e2e.php` on a staging database, then check each role's navigation on a phone (Chrome DevTools device mode 320/375/390/430/768/1024/1440).
