# Administrator Manual

## First-time configuration (dashboard "Go-live checklist")
1. **Settings → Company & branding**: legal name, address and GSTIN (printed on PDFs), date format, financial-year start month.
2. **Organization**: branches (codes, address, optional office latitude/longitude for geofence), departments, designations, holidays (company-wide or per branch).
3. **Shifts**: review the seeded *General Shift* (times, grace, break, full/half-day minutes, weekly offs, overtime threshold). Create morning/evening/flexible shifts. Rotate shifts with date-ranged **Shift assignments**.
4. **Attendance policies**: self check-in, WFH/field allowed, GPS required, geofence, extra late grace, late → half day, overtime tracking. Assign a policy per branch.
5. **Leave types**: set quotas (seeded at 0), accrual (annual/monthly/none), carry-forward and caps, half-day, negative balance, attachment rule, notice days. Use **Leave → Balances → Credit annual quotas** to initialise.
6. **Payroll → Statutory rules**: enter PF, ESI and PT rules verified by HR/Accounts with effective dates (PT per state with slabs). Nothing is hard-coded.
7. **Employees**: create records (ID auto-generated), salary structure (Employee → Salary structure), then **Create system login** with a role.
8. **Banks & NBFCs**: add lenders, branches, contacts and per-product indicative criteria (used by *Compare lenders*).
9. **Loan products**: limits, indicative ranges, eligibility and **required documents**.
10. **Commission rules**: lender receivables and DSA/dealer/distributor/employee/team-leader/branch payables (fixed, percent or slab; effective dates; TDS; caps; priority).
11. **Settings → Email (SMTP)** and **Send test email**.
12. **Website Lead API** key and **cron job** (Settings → Cron & system).

## Roles and permissions
- 14 system roles are seeded. **Roles & Permissions** lets you edit permissions and create custom roles (copy from an existing role).
- **Data access** per role: *Own*, *Team* (reporting line), *Branch* (assigned branches; add more under the user's "Additional branch access"), *Company*.
- Partner portal roles (DSA / dealer) are always limited to their own partner records.
- Permission and role changes are audited and apply on the user's next request.

## Users
Suspend, re-activate, unlock, reset password (temporary password emailed or shown once), force password change, sign out everywhere. The last active Super Admin cannot be removed or suspended.

## Workflow
**Settings → Workflow stages**: rename/reorder/colour stages, require remarks, add stages, and edit the allowed-transition matrix. Built-in automation stages (Assigned, Contacted, Converted, Submitted/Under review, Sanctioned, Disbursed, Commission stages) cannot be deactivated. Sanctioned/Disbursed are set only from lender confirmations on bank submissions.

## Payroll cycle
1. Ensure attendance, leave approvals, adjustments (incentives/bonus/deductions), advances and approved "via payroll" reimbursements are complete.
2. **Payroll → Generate draft** for a completed month (company-wide or per branch). Regenerate as often as needed while in draft.
3. Review rows (paid days, LOP, rule snapshot). **Approve** (applies adjustments and advance recoveries; freezes attendance for the month) → **Lock & issue payslips** → export **Bank statement** → **Record payment** with UTR.
Finalised payroll never changes when settings change later; corrections go into next month's adjustments.

## Commissions and payouts
Disbursement recorded → **Preview & calculate commissions** (shows rule used per party) → a *different* user **approves** (maker-checker) → record lender **receipts** → **Payouts**: create from approved payables → submit → approve (different user) → record payment (unique UTR). Corrections use **adjustments / reversals / clawbacks**, each approved by another user; completed records are never edited.

## Data protection
- PAN and bank account numbers are AES-256-GCM encrypted; screens show the last 4 digits. "Reveal" is permission-gated and audited.
- Documents are stored outside the web root and streamed only after permission + scope checks; sensitive document types need *Access sensitive identity documents*. Every view/download is audited.
- Settings → Data retention: purge windows for API/audit logs, and a review flag for inactive customers (no automatic deletion).
- Avoid collecting full Aadhaar numbers; there is no Aadhaar/credit-bureau/bank-data integration.

## Monitoring
Audit log (filter by user/module/action/record; export), Login history (failed attempts in 24h), API request logs, Cron runs, Backups.
