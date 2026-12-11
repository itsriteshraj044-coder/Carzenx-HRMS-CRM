# Deploying Carzenx Business Suite on Hostinger (no SSH required)

Target: `https://app.carzenx.in/` on Hostinger shared / cloud hosting with hPanel.

## 1. Prerequisites
- Hostinger plan with PHP 8.2+ and MySQL/MariaDB.
- The release ZIP `carzenx-business-suite-<version>.zip` (contains `vendor/` and compiled assets).

## 2. Create the subdomain
1. hPanel → **Domains → Subdomains** → create `app` for `carzenx.in`.
2. Choose a **custom folder**, e.g. `public_html/app-suite/public`.
   The application files go in `public_html/app-suite/`; only `public/` is web-accessible.
   If your plan cannot point the subdomain at `/public`, point it at `public_html/app-suite` — the root `.htaccess` forwards requests into `public/` and denies `app/`, `config/`, `storage/`, `vendor/`, etc. Verify step 11.

## 3. Select PHP version and extensions
hPanel → **Advanced → PHP Configuration**: PHP **8.2 or 8.3**. Ensure enabled: `pdo_mysql, mbstring, openssl, bcmath, fileinfo, gd, dom, xml, zip, curl`.
Recommended options: `upload_max_filesize = 10M`, `post_max_size = 12M`, `memory_limit = 256M`, `max_execution_time = 120`.

## 4. Create the database
hPanel → **Databases → MySQL Databases**: create database (e.g. `u123_carzenx`), user and a strong password; the wizard grants **All privileges** on that database. Note host (`localhost`), name, user, password.

## 5. Upload files
hPanel → **Files → File Manager** → `public_html/` → create `app-suite` → Upload the ZIP → **Extract**. Move the contents of the extracted `carzenx-suite/` folder up into `app-suite/` (so `app-suite/public/index.php` exists). Delete the ZIP afterwards.
(FTP alternative: upload the extracted folder with FileZilla.)

## 6. Permissions
Folders `755`, files `644`. `storage/` and its sub-folders must be writable by PHP (`755` works on Hostinger; use `775` only if needed). The installer writes `.env` in `app-suite/` — make that folder writable during installation.

## 7. SSL / HTTPS
hPanel → **Security → SSL** → install the free SSL for `app.carzenx.in` and enable **Force HTTPS**. The app also redirects to HTTPS and sends HSTS.

## 8. Run the installation wizard
1. Visit `https://app.carzenx.in/install`.
2. Setup code: open `app-suite/storage/setup.secret` in File Manager and paste the code (or set `SETUP_SECRET` in a pre-created `.env`).
3. Requirements must all be green.
4. Enter company, application URL, database details, Super Admin name/email/password, timezone (Asia/Kolkata), currency (INR) → **Install now**.
The installer creates tables, seeds configuration (no business data), creates the Super Admin, generates `APP_KEY` and `CRON_TOKEN`, writes `.env`, creates `storage/installed.lock`, deletes the setup code and permanently disables `/install`.

**Back up `.env` securely** (password manager / offline). `APP_KEY` decrypts PAN and bank numbers; losing it makes them unreadable.

### Alternative: phpMyAdmin import
hPanel → Databases → **phpMyAdmin** → select the empty database → **Import** `database/database.sql`. Then run the installer (step 8): it detects the applied migrations, seeds configuration and creates the Super Admin.

## 9. SMTP email
Create a mailbox (hPanel → Emails), then in the app: **Settings → Email (SMTP)** → host `smtp.hostinger.com`, port `465`, SSL, full mailbox address and password → **Send test email**. Required for password reset, OTP and email notifications.

## 10. Cron jobs
hPanel → **Advanced → Cron Jobs** → Custom, every 5 minutes (`*/5 * * * *`):
```
/usr/bin/php /home/<username>/domains/carzenx.in/public_html/app-suite/cron/run.php
```
(The exact path is shown in **Settings → Cron & system**.) If PHP cron is unavailable, use the URL form shown on the same page with the private `CRON_TOKEN`.

## 11. Verify protection (must return 403/404)
```
https://app.carzenx.in/../.env            https://app.carzenx.in/storage/logs/
https://app.carzenx.in/app/bootstrap.php   https://app.carzenx.in/vendor/autoload.php
https://app.carzenx.in/database/database.sql
https://app.carzenx.in/install             (redirects to /login after installation)
```
Uploaded documents are only reachable through authenticated routes like `/documents/{id}/view`.

## 12. Production settings
`.env`: `APP_ENV=production`, `APP_DEBUG=false`, `FORCE_HTTPS=true`. Never enable debug in production.

## 13. Go-live checklist (also shown on the dashboard)
Branches → departments/designations → review shift → leave quotas → PF/ESI/PT rules → banks + lender product criteria → product document lists → commission rules → SMTP → employees + logins → website API key → cron.

## 14. Test production functionality
Sign in as Super Admin; create a test branch/employee; check in/out; create a lead from the phone; submit a test API lead from the website server; generate a report export; create a database backup and download it. Remove test records afterwards.

## 15. Updating safely
> **Recommended:** automatic deploys from GitHub on every push (files + new DB migrations, with a backup first). See `docs/AUTO_DEPLOY.md`. The manual steps below remain the fallback.

1. **Settings → Backups → Back up database** and **Back up documents**, then download both.
2. Put the site in maintenance if desired (temporarily rename `public/index.php` and upload a static notice).
3. Upload the new release over the existing files **except** `.env` and `storage/`.
4. Sign in as Super Admin → **Settings → Cron & system → Database migrations**. If the release added migrations, click **Back up & run pending migrations** (a database backup is taken automatically first; new permissions are synchronised).
5. Clear `storage/cache/*.cache`. Test sign-in and key pages.

## 16. Backups
See `docs/BACKUP_AND_RESTORE.md`. Hostinger also keeps automatic backups (hPanel → Files → Backups) — use both.
