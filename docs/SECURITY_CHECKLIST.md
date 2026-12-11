# Security Checklist

Status legend: ✅ implemented in code · 🔧 configure at deployment · 📋 organisational process.

## Application
- ✅ PDO prepared statements everywhere; identifiers validated (`DB::ident`) before interpolation.
- ✅ Output escaping via `e()`; letter templates sanitised (tag allow-list, event/style/href attributes stripped).
- ✅ CSRF token on every non-GET request (except the stateless API with bearer keys and the token-protected cron URL).
- ✅ Content-Security-Policy (`script-src 'self'`, no inline scripts), `X-Frame-Options: DENY`, `frame-ancestors 'none'`, nosniff, Referrer-Policy, Permissions-Policy, COOP, HSTS on HTTPS.
- ✅ Passwords: `password_hash` (bcrypt/argon per PHP default), rehash on login, strength rules, forced change, history of change date.
- ✅ Sessions: strict mode, HttpOnly, SameSite=Lax, Secure on HTTPS, ID regeneration on login, idle (60 min) and absolute (12 h) timeouts, user-agent binding, server-side revocation list, "sign out everywhere".
- ✅ Login: generic errors, per-IP and per-email rate limits, configurable lockout, login history, optional email OTP.
- ✅ Password reset tokens: 256-bit random, SHA-256 hashed, 60-minute expiry, single use, revoke sessions on reset.
- ✅ Authorization: every route has a permission middleware or an explicit check; record-level scope (`Scope::where/assert`) for own/team/branch/company and partner portals; 404 on out-of-scope records.
- ✅ Maker-checker: commissions, adjustments and payouts must be approved by a different user; self-approval of leave/corrections/expenses blocked.
- ✅ Financial integrity: bcmath decimal arithmetic, DB transactions with row locks, unique keys preventing duplicate commissions/payouts/payment references, snapshots of rules on payroll and commission records, no edits to completed records.
- ✅ Uploads: extension allow-list, MIME sniffing (finfo), size limit, image validation, executable-content rejection, random names, storage outside web root, served by authenticated controllers with `Content-Disposition` and sandbox CSP.
- ✅ Encryption: AES-256-GCM for PAN and bank account numbers; masked display; audited reveal.
- ✅ Audit log: user, role, action, module, record, diff (sensitive keys redacted), IP, timestamp; no edit/delete routes.
- ✅ Errors: generic messages + reference ID in production; details only in `storage/logs`.
- ✅ Spreadsheet formula-injection neutralised in CSV/XLSX exports.
- ✅ API: hashed keys, scopes, IP allow-list, per-key and per-IP rate limits, JSON-only, request logs with masked mobile, idempotency via `external_ref`.
- ✅ Installer: one-time setup code, refuses non-empty installations, writes `installed.lock`, then unreachable.

## Deployment (🔧)
- [ ] Document root points at `public/` (or root `.htaccess` deny rules verified).
- [ ] HTTPS certificate installed; Force HTTPS on.
- [ ] `.env` has `APP_ENV=production`, `APP_DEBUG=false`; file not web-accessible (verify URL returns 403/404).
- [ ] `APP_KEY` backed up offline.
- [ ] `storage/` not web-accessible (verify `/storage/logs/` returns 403/404).
- [ ] Database user has privileges only on the application database.
- [ ] SMTP configured with a dedicated mailbox and strong password.
- [ ] Cron job configured; `CRON_TOKEN` kept private.
- [ ] Super Admin uses a unique password and email OTP.

## Organisational (📋)
- [ ] Review roles/permissions quarterly; remove leavers promptly (Employee → Complete exit revokes access).
- [ ] Review audit and login logs weekly for anomalies.
- [ ] Keep off-site copies of backups; test restoration quarterly.
- [ ] Define retention periods with legal/compliance and set them in Settings → Data retention.
- [ ] Obtain and record customer consent; collect only necessary documents; avoid full Aadhaar numbers.
- [ ] This software supports — but does not by itself guarantee — compliance with applicable Indian data-protection requirements.
