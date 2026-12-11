# Automatic deployment: GitHub → Hostinger

Every `git push` to `main` runs `.github/workflows/deploy.yml`:

1. **Checks** – PHP syntax, unit tests, route/schema/resource integrity and the
   **migration data-safety check** (`tests/check_migrations.php`). If anything fails, nothing is deployed.
2. **Build** – `composer install --no-dev` (creates `vendor/`) and `npm run build` (CSS, Chart.js, Lucide, fonts).
3. **Upload** – only the files that changed since the last deploy are uploaded over FTPS.
   `.env`, everything in `storage/` (uploads, backups, logs, sessions, `installed.lock`) are **never**
   uploaded, overwritten or deleted, because they are not in the repository.
4. **Database** – the workflow calls `POST /deploy/migrate`. The app then
   takes a full database backup (Settings → Backups, trigger `deploy`), runs **only the new**
   `database/migrations/*.sql` files, re-syncs permissions and clears the cache.
5. **Smoke test** – `GET /login` must answer.

Progress and logs: GitHub repo → **Actions** tab.

## One-time setup

### A. Hostinger
1. Set up the site once as described in `DEPLOYMENT.md` steps 2–4 (subdomain, PHP 8.2+, database).
2. hPanel → **Files → FTP Accounts**: note the FTP host (e.g. `ftp.carzenx.in` or the server IP),
   username and password. Note which folder the FTP account opens in, so you know the path to the
   application folder (`app-suite/`, the folder that will contain `public/`, `app/`, `vendor/` …).

### B. GitHub repository → Settings → Secrets and variables → Actions
**Secrets**

| Name | Value |
|---|---|
| `FTP_SERVER` | FTP host from hPanel (no `ftp://`) |
| `FTP_USERNAME` | FTP username |
| `FTP_PASSWORD` | FTP password |
| `FTP_SERVER_DIR` | path of the application folder as seen by FTP, **ending with `/`**, e.g. `public_html/app-suite/` or `domains/carzenx.in/public_html/app-suite/` |
| `DEPLOY_TOKEN` | a long random string (64 hex chars) – the **same** value goes into the server `.env` |

**Variables**

| Name | Value |
|---|---|
| `APP_URL` | `https://app.carzenx.in` (no trailing slash) |
| `FTP_PROTOCOL` | optional – `ftps` (default). Use `ftp` only if FTPS does not connect. |
| `FTP_PORT` | optional – `21` (default) |

### C. First deploy
1. Push to `main` (or Actions → *Test & deploy to Hostinger* → **Run workflow**). The first upload
   sends every file including `vendor/` and takes a few minutes; later deploys upload only changes.
2. Open `https://app.carzenx.in/install` and finish the installer (`DEPLOYMENT.md` step 8).
   (On this first run the database step shows a "not installed yet" warning – that is expected.)
3. hPanel File Manager → edit `app-suite/.env` → add the line
   `DEPLOY_TOKEN=<same value as the GitHub secret>`.
4. Push again (or re-run the workflow): the database step should now report `HTTP 200`.

## Rules for changing the database (so data is never lost)

- **Never edit, rename or delete an existing migration file.** Production already ran it. CI blocks this.
- Every schema change is a **new** file: `database/migrations/005_short_description.sql`, `006_…`.
- Changes must be **additive**: `CREATE TABLE IF NOT EXISTS`, `ALTER TABLE … ADD COLUMN …` (nullable
  or with a `DEFAULT`), `ADD INDEX`, `INSERT … ON DUPLICATE KEY UPDATE` for configuration rows.
- `DROP`, `TRUNCATE`, `DELETE FROM`, `RENAME`, `MODIFY`/`CHANGE COLUMN` are blocked by CI. If one is truly
  needed after review, put `-- @allow-destructive: <reason>` on the line directly above it – and take a
  manual backup first.
- One statement per line-ending `;` (the migrator splits on `;` at the end of a line).
- Test locally first: `php tests/check_migrations.php`, then apply on the local DB via
  Settings → Cron & system → *Back up & run pending migrations*.

## If something goes wrong
- A failed check stops the workflow before upload – the live site is untouched.
- A failed migration: the workflow turns red, the pre-migration backup is in **Settings → Backups**
  (and `storage/backups/`). Fix with a new migration and push again; restore from the backup only if
  data was damaged (`docs/BACKUP_AND_RESTORE.md`).
- Roll back code: `git revert <commit>` and push – the previous files are re-deployed.
- Never delete `.ftp-deploy-sync-state.json` on the server (if deleted, the next deploy simply re-uploads everything).
