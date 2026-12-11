# Carzenx Business Suite — Development Progress

Last updated: 2026-12-09

## Starting point
The workspace was **empty** at the start of this session (no code, no progress file). All phases were built in this session.

## Phase status
| Phase | Status |
|---|---|
| 1 Foundation (framework, schema, installer, auth, RBAC, design system, layout) | ✅ Code complete |
| 2 HRMS (organisation, employees, attendance, shifts, leave, payroll, recruitment, performance, self-service, helpdesk) | ✅ Code complete |
| 3 CRM (leads, customers, products, applications, documents, bank submissions, follow-ups, RTO) | ✅ Code complete |
| 4 Partners (banks, DSA, dealers, distributors, partner portals) | ✅ Code complete |
| 5 Finance (commission engine, receipts, adjustments, payouts, expenses, finance dashboard, reconciliation) | ✅ Code complete |
| 6 Integrations & reports (website API, notifications, search, 27 reports, PDF/Excel, settings, workflow editor) | ✅ Code complete |
| 7 Production readiness | ✅ Unit, static, DB end-to-end and HTTP crawl tests pass · ⚠️ visual/mobile check pending |

## Completed features (highlights)
- Core: PDO/transactions, router + middleware, hardened sessions with revocation, CSRF, login rate-limit/lockout/OTP, password reset, data scopes (own/team/branch/company + partner portals), validator (Indian formats), AES-256-GCM field encryption, bcmath money, numbering sequences, private file storage, audit log, notifications + email queue, CSP and security headers.
- Installer: one-time setup code, requirements check, DB validation, migrations, config seeding, Super Admin, `.env` + `APP_KEY` + `CRON_TOKEN`, install lock.
- 14 roles, ~150 permissions, custom roles with permission matrix, users admin (suspend/unlock/reset/force/revoke).
- HRMS: employees (encrypted PAN/bank, documents with versioning + verification, onboarding checklist, timeline, lifecycle: confirm/promote/transfer/resign/terminate/exit, login creation, org chart); attendance (server timestamps, office/field/WFH, optional GPS + geofence, breaks, late/early/half-day/overtime, corrections, manual entry, monthly calendar, export); shifts + rotation + change requests; leave (quotas, annual/monthly accrual, carry-forward, half days, overlap & balance checks, approvals, cancellation, attendance sync, calendar, balances/adjustments); payroll (salary structure versions, date-effective PF/ESI/PT rules + PT slabs, LOP from attendance/leave, adjustments, advances/loans, reimbursements, approve → lock → pay, payslip PDF, bank statement, register export, rule snapshots); recruitment Kanban, interviews, candidate → employee, offer/appointment/experience/relieving/salary-certificate letters (templated PDFs); performance (KPIs computed from CRM data, targets, goals, reviews, PIPs, leaderboard); self-service workspace; HR helpdesk; announcements; policies.
- CRM: leads (form + duplicate warnings, import CSV/XLSX, export, Kanban with workflow rules, bulk assign/round-robin/archive, activities, templates, WhatsApp/call links, merge, consent records, UTM); customers + 360° view; vehicles; loan products + required documents; applications (conversion, configurable stages/transitions, checklists, EMI); bank submissions with lender-confirmed sanction/disbursal; secure documents; follow-ups (today/overdue/upcoming/calendar, outcomes, auto next); lender comparison; bank performance; RTO services with checklists and completion documents.
- Partners: banks/NBFCs (branches, criteria), DSA & dealer registration → approval → portal login; distributors (one level); partner documents; statements; DSA/dealer portal (submit leads, upload documents, track applications, commissions, payouts, PDFs).
- Finance: commission rules (fixed/percent/slab, caps, TDS, effective dates, priority), calculation preview, rule snapshots, maker-checker approval, receipts, adjustments/reversals/clawbacks, payouts with duplicate protection, expenses (2-level approval, limits, receipts, payroll/direct payment), finance dashboard (volume vs revenue), reconciliation, statements.
- Platform: global search, notification centre + preferences, 27 reports (Excel/CSV/PDF/print), settings (company, ID formats, security, CRM, payroll, SMTP, retention, backup, cron), workflow editor, website lead API (+ docs, logs), backups (DB dump + documents zip), cron jobs, in-app migration runner.

## Known issues / limitations
- Visual / mobile check in a real browser still pending (Chrome extension unavailable).
- Local XLSX could not be exercised (no `zip` in local PHP); CSV fallback works.
- Interest/EMI shown are indicative; statutory, leave, commission values must be configured by the client.
- No automated WhatsApp/SMS sending (click-to-chat and copy only, by design).

## Database migrations
- 001_core.sql, 002_hrms.sql, 003_crm.sql, 004_finance_ops.sql (combined in `database/database.sql`).

## Test results
- `php -l`: all files pass · `tests/run.php`: 44/44 · `check_routes`: 574 routes OK · `check_schema`: 1,237 refs OK · `check_resources`: 419 fields OK · HTTP smoke test of installer/CSRF/headers: OK.
- `tests/e2e.php`: **17/17 pass** on isolated MariaDB · HTTP crawl: 0 errors across ~1,500 page loads in 6 roles incl. DSA portal · API: all cases verified.

## Next tasks
1. Open the app on a phone / DevTools device mode and check layouts.
2. Install on a staging subdomain; click through every role (Super Admin, HR, branch manager, sales exec, processor, accounts, DSA, dealer) on desktop and phone widths.
3. Client inputs: verified PF/ESI/PT rules, leave quotas, commission rules, lender criteria, branches, SMTP mailbox.
4. Add the server-side forwarding snippet to carzenx.in (only with Carzenx's authorisation).
