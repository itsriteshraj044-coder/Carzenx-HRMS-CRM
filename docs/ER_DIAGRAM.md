# Entity-Relationship Overview

121 InnoDB / utf8mb4 tables in four migrations. The diagrams show the principal relationships (Mermaid; renders on GitHub / VS Code). Full definitions: `database/migrations/*.sql`.

## Identity, organisation & HR
```mermaid
erDiagram
  branches ||--o{ branches : "parent (regional)"
  branches ||--o{ employees : employs
  departments ||--o{ designations : has
  departments ||--o{ employees : groups
  designations ||--o{ employees : titles
  employees ||--o{ employees : "reports to"
  users ||--o| employees : "login for"
  users ||--o{ user_roles : has
  roles ||--o{ user_roles : grants
  roles ||--o{ role_permissions : has
  permissions ||--o{ role_permissions : in
  users ||--o{ user_branches : "extra access"
  users ||--o{ user_sessions : sessions
  users ||--o{ notifications : receives
  employees ||--o{ employee_documents : uploads
  employees ||--o{ employee_events : timeline
  employees ||--o{ employee_onboarding : checklist
  employees ||--o{ employee_salary_structures : "salary versions"
  shifts ||--o{ shift_assignments : rota
  employees ||--o{ shift_assignments : assigned
  employees ||--o{ attendance : "one per day"
  attendance ||--o{ attendance_breaks : breaks
  employees ||--o{ attendance_corrections : requests
  leave_types ||--o{ leave_balances : "per FY"
  employees ||--o{ leave_requests : applies
  employees ||--o{ leave_ledger : "balance history"
  payroll_runs ||--o{ payroll : contains
  employees ||--o{ payroll : paid
  payroll ||--o{ payroll_items : lines
  payroll ||--o| payslips : issues
  statutory_rules ||--o{ pt_slabs : slabs
  recruitment_jobs ||--o{ candidates : applicants
  candidates ||--o{ interviews : rounds
  kpis ||--o{ targets : measures
  employees ||--o{ performance_reviews : reviewed
  employees ||--o{ hr_tickets : raises
```

## CRM, lenders & partners
```mermaid
erDiagram
  workflow_stages ||--o{ workflow_transitions : "from/to"
  workflow_stages ||--o{ leads : stage
  workflow_stages ||--o{ loan_applications : stage
  lead_sources ||--o{ leads : source
  users ||--o{ leads : owns
  dsa_partners ||--o{ leads : refers
  dealers ||--o{ leads : refers
  distributors ||--o{ dsa_partners : manages
  distributors ||--o{ dealers : manages
  leads ||--o{ lead_activities : timeline
  leads ||--o{ lead_status_history : stages
  leads ||--o{ lead_assignments : assignments
  leads ||--o{ consent_records : consent
  customers ||--o{ leads : "converted from"
  customers ||--o{ vehicles : owns
  customers ||--o{ loan_applications : applies
  loan_products ||--o{ loan_applications : product
  loan_products ||--o{ loan_product_documents : requires
  document_types ||--o{ loan_documents : typed
  loan_applications ||--o{ loan_documents : documents
  loan_applications ||--o{ loan_status_history : history
  loan_applications ||--o{ bank_submissions : "one per lender"
  bank_partners ||--o{ bank_submissions : receives
  bank_partners ||--o{ bank_products : criteria
  bank_partners ||--o{ bank_branches : branches
  bank_submissions ||--o{ bank_submission_history : "lender decisions"
  follow_ups }o--|| users : assigned
  customers ||--o{ rto_requests : services
  rto_requests ||--o{ rto_documents : documents
```

## Finance & operations
```mermaid
erDiagram
  commission_rules ||--o{ commission_rule_slabs : slabs
  commission_rules ||--o{ commissions : "applied (snapshot)"
  bank_submissions ||--o{ commissions : "per party (unique)"
  commissions ||--o{ commission_adjustments : corrections
  commissions ||--o{ commission_receipts : receipts
  payouts ||--o{ payout_items : includes
  commissions ||--o{ payout_items : "one active payout"
  expense_categories ||--o{ expenses : category
  employees ||--o{ expenses : claims
  expenses ||--o| reimbursements : reimbursed
  tasks ||--o{ tasks : subtasks
  tasks ||--o{ task_checklist_items : checklist
  tasks ||--o{ task_comments : comments
  tasks ||--o{ task_participants : participants
  api_keys ||--o{ api_logs : calls
```

## Integrity rules enforced by the schema
- `attendance (employee_id, date)` unique; `leave_balances (employee, type, FY)` unique; `payroll (run, employee)` unique; `payroll_runs (month, branch_key)` unique.
- `commissions (bank_submission_id, direction, party_type, party_id)` unique → no duplicate commission.
- `payout_items.active_key` unique while a payout is unsettled → a commission cannot sit in two payouts; `payouts (party_type, payment_reference)` unique → no reused UTR.
- All money columns are `DECIMAL`; soft deletes (`deleted_at`) on business entities; history tables for leads, applications, lender decisions, leave ledger, employee events and RTO status.
