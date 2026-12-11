# Automatic deployment: GitHub → Hostinger (SSH)

Every `git push` to `main` runs `.github/workflows/deploy.yml`:

1. **Checks** – PHP syntax, unit tests, route/schema/resource integrity and the
   **migration data-safety check** (`tests/check_migrations.php`). If anything fails, nothing is deployed.
2. **Server check** – SSH login works, the target folder exists, PHP CLI is 8.2+.
3. **Build** – `composer install --no-dev` (creates `vendor/`) and `npm run build` (CSS, Chart.js, Lucide, fonts).
4. **Sync** – `rsync` over SSH uploads only changed files and removes files that were deleted from the repo.
   **Protected on the server, never overwritten or deleted:** `.env`, `storage/` (uploads, backups, logs,
   sessions, `installed.lock`), `.well-known/`, `.user.ini`, `php.ini`.
5. **Database** – `php cron/deploy.php` on the server: if there are new migration files it first takes a full
   database backup (Settings → Backups), then runs **only the new** `database/migrations/*.sql` files,
   re-syncs permissions and clears the cache. Already-applied migrations are never re-run.
6. **Smoke test** – `GET /login` must answer.

Progress and logs: GitHub repo → **Actions** tab.

## One-time setup

### A. Hostinger
1. hPanel → **Advanced → SSH Access** → enable SSH. Note IP, port and username.
2. Same page → **SSH keys → Add SSH key** → paste the deploy **public** key
   (`ssh-ed25519 … github-actions-deploy@carzenx-hrms`).
3. PHP version 8.2+ (hPanel → Advanced → PHP Configuration).

### B. GitHub repository → Settings → Secrets and variables → Actions
**Secret**

| Name | Value |
|---|---|
| `SSH_PRIVATE_KEY` | the deploy **private** key (whole file, including the BEGIN/END lines) |

**Variables**

| Name | Example |
|---|---|
| `SSH_HOST` | `82.25.107.148` |
| `SSH_PORT` | `65002` |
| `SSH_USER` | `u678047288` |
| `DEPLOY_PATH` | `domains/<your-domain>/public_html` (relative to the SSH home folder) |
| `SSH_KNOWN_HOSTS` | output of `ssh-keyscan -p 65002 82.25.107.148` (pins the server's identity) |
| `APP_URL` | `https://<your-domain>` (no trailing slash) |
| `PHP_BIN` | optional – only if `php` on the server is older than 8.2, e.g. `/opt/alt/php82/usr/bin/php` |

`DEPLOY_PATH` must be inside a `public_html` folder (the workflow refuses anything else, so a typo can never
sync into the home directory). The application lives directly in `public_html`; the root `.htaccess`
forwards requests into `public/` and blocks `app/`, `config/`, `storage/`, `vendor/`, `.env` etc.

### C. First deploy
1. Push to `main` (or Actions → *Test & deploy to Hostinger* → **Run workflow**).
   Any Hostinger placeholder files in `public_html` (e.g. `default.php`) are removed by the sync.
2. Open `https://<your-domain>/install` and finish the installer (`DEPLOYMENT.md` step 8).
   (On this first run the database step prints "not installed yet" – expected.)
3. From then on every push updates files **and** the database automatically.

## Rules for changing the database (so data is never lost)

- **Never edit, rename or delete an existing migration file.** Production already ran it. CI blocks this.
- Every schema change is a **new** file: `database/migrations/005_short_description.sql`, `006_…`.
- Changes must be **additive**: `CREATE TABLE IF NOT EXISTS`, `ALTER TABLE … ADD COLUMN …` (nullable
  or with a `DEFAULT`), `ADD INDEX`, `INSERT … ON DUPLICATE KEY UPDATE` for configuration rows.
- `DROP`, `TRUNCATE`, `DELETE FROM`, `RENAME`, `MODIFY`/`CHANGE COLUMN` are blocked by CI. If one is truly
  needed after review, put `-- @allow-destructive: <reason>` on the line directly above it – and take a
  manual backup first.
- One statement per line-ending `;` (the migrator splits on `;` at the end of a line).
- Test locally first: `php tests/check_migrations.php`, then `php cron/deploy.php` against the local DB.

## If something goes wrong
- A failed check / SSH problem stops the workflow before anything is uploaded – the live site is untouched.
- A failed migration: the workflow turns red; the pre-migration backup is in **Settings → Backups**
  (`storage/backups/`). Fix with a new migration and push again; restore only if data was damaged
  (`docs/BACKUP_AND_RESTORE.md`).
- Roll back code: `git revert <commit>` and push – the previous files are re-deployed.

## Without SSH (fallback)
`POST /deploy/migrate` with header `X-Deploy-Token: <DEPLOY_TOKEN from .env>` runs the same database step
over HTTPS. Files then have to be uploaded another way (FTP / File Manager).
