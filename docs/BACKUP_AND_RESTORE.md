# Backup & Restore Guide

## What to back up
| Item | Where | How |
|---|---|---|
| Database | MySQL | App: **Backups → Back up database** (gzip SQL); Hostinger hPanel backups; phpMyAdmin Export |
| Documents | `storage/private/` | App: **Backups → Back up documents** (zip; needs PHP zip) or File Manager → compress & download |
| Configuration | `.env` (APP_KEY, DB, CRON_TOKEN) | Copy to a password manager / offline storage — **without APP_KEY encrypted PAN/bank data cannot be decrypted** |

## Schedules
- Settings → Backups: enable automatic database backups (daily or weekly, run by cron between 00:00–05:59), keep the last N.
- Download backups regularly and keep an **off-site** copy. Backups are stored in `storage/backups` (deny-all) and only Super Admin / users with *Create & download backups* can access them; downloads are audited.
- Before every application update, take both backups.

## Restore — database
1. Create (or empty) the target database in hPanel.
2. Extract the `.sql.gz` locally (7-Zip / `gunzip`).
3. phpMyAdmin → select database → **Import** the `.sql` (for large files use hPanel's import or split the file).
4. Ensure `.env` points at this database and contains the **original APP_KEY**.
5. Ensure `storage/installed.lock` exists (the installer must not run on a restored system).
6. Sign in and spot-check employees (PAN shown masked → reveal works), payroll and recent leads.

## Restore — documents
Extract the documents zip so files land in `storage/private/` with the same sub-folders (`customer-docs/…`, `employee-docs/…`). Permissions `755`/`644`.

## Full disaster recovery
1. New Hostinger site + database (DEPLOYMENT.md steps 2–7).
2. Upload the same release version.
3. Restore `.env` (with original `APP_KEY`), database and documents as above; create `storage/installed.lock` with any text.
4. Re-create the cron job and verify protected URLs (DEPLOYMENT.md §11).
5. Run **Settings → Cron & system → migrations** if the release is newer than the backup.

## Verification
After any restore: test sign-in, open a document, download a payslip, run a report export, and check the dashboard numbers against the pre-incident values recorded in your last export.
