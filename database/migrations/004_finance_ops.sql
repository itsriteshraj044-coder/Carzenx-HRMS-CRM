-- 004_finance_ops: commissions, payouts, expenses, reimbursements, tasks
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS commission_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  party_type ENUM('bank','dsa','dealer','distributor','employee','team_leader','branch') NOT NULL,
  direction ENUM('receivable','payable') NOT NULL COMMENT 'receivable = lender pays Carzenx; payable = Carzenx pays party',
  bank_partner_id INT UNSIGNED NULL,
  loan_product_id INT UNSIGNED NULL,
  dsa_partner_id INT UNSIGNED NULL COMMENT 'NULL = all DSAs',
  dealer_id INT UNSIGNED NULL,
  distributor_id INT UNSIGNED NULL,
  employee_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  calc_type ENUM('fixed','percent','slab') NOT NULL,
  value DECIMAL(14,4) NULL COMMENT 'fixed amount or percent; ignored for slab',
  base ENUM('disbursed_amount','bank_commission') NOT NULL DEFAULT 'disbursed_amount',
  tds_percent DECIMAL(5,2) NULL,
  min_amount DECIMAL(12,2) NULL,
  max_amount DECIMAL(12,2) NULL COMMENT 'cap per transaction',
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  priority SMALLINT NOT NULL DEFAULT 0 COMMENT 'higher wins when several rules match',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_cr_party (party_type, is_active, effective_from),
  CONSTRAINT fk_cr_bank FOREIGN KEY (bank_partner_id) REFERENCES bank_partners(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_product FOREIGN KEY (loan_product_id) REFERENCES loan_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_dsa FOREIGN KEY (dsa_partner_id) REFERENCES dsa_partners(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_dist FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_cr_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_rule_slabs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rule_id INT UNSIGNED NOT NULL,
  min_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  max_amount DECIMAL(14,2) NULL,
  calc_type ENUM('fixed','percent') NOT NULL,
  value DECIMAL(14,4) NOT NULL,
  KEY idx_slab_rule (rule_id, min_amount),
  CONSTRAINT fk_slab_rule FOREIGN KEY (rule_id) REFERENCES commission_rules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commission_no VARCHAR(30) NOT NULL,
  loan_application_id INT UNSIGNED NOT NULL,
  bank_submission_id INT UNSIGNED NOT NULL,
  direction ENUM('receivable','payable') NOT NULL,
  party_type ENUM('bank','dsa','dealer','distributor','employee','team_leader','branch') NOT NULL,
  party_id INT UNSIGNED NOT NULL,
  party_name VARCHAR(190) NOT NULL,
  branch_id INT UNSIGNED NULL,
  rule_id INT UNSIGNED NULL,
  rule_snapshot TEXT NOT NULL COMMENT 'human-readable copy of the rule used',
  calc_type VARCHAR(10) NOT NULL,
  rate DECIMAL(14,4) NULL,
  base_amount DECIMAL(14,2) NOT NULL,
  gross_amount DECIMAL(14,2) NOT NULL,
  tds_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
  tds_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  adjustments_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  net_amount DECIMAL(14,2) NOT NULL,
  received_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  disbursement_date DATE NULL,
  status ENUM('calculated','approved','partially_received','received','in_payout','paid','reversed','cancelled') NOT NULL DEFAULT 'calculated',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  remarks VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_commission_no (commission_no),
  UNIQUE KEY uq_commission_party (bank_submission_id, direction, party_type, party_id),
  KEY idx_comm_status (direction, status),
  KEY idx_comm_party (party_type, party_id, status),
  KEY idx_comm_date (disbursement_date),
  CONSTRAINT fk_comm_app FOREIGN KEY (loan_application_id) REFERENCES loan_applications(id),
  CONSTRAINT fk_comm_bs FOREIGN KEY (bank_submission_id) REFERENCES bank_submissions(id),
  CONSTRAINT fk_comm_rule FOREIGN KEY (rule_id) REFERENCES commission_rules(id) ON DELETE SET NULL,
  CONSTRAINT fk_comm_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_adjustments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commission_id INT UNSIGNED NOT NULL,
  type ENUM('adjustment','reversal','clawback') NOT NULL,
  amount DECIMAL(14,2) NOT NULL COMMENT 'signed: negative reduces the commission',
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  created_by INT UNSIGNED NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_cadj (commission_id, status),
  CONSTRAINT fk_cadj_comm FOREIGN KEY (commission_id) REFERENCES commissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_receipts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  commission_id INT UNSIGNED NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  received_on DATE NOT NULL,
  reference VARCHAR(100) NOT NULL,
  file_id BIGINT UNSIGNED NULL,
  remarks VARCHAR(500) NULL,
  recorded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_crcpt (commission_id),
  KEY idx_crcpt_date (received_on),
  CONSTRAINT fk_crcpt_comm FOREIGN KEY (commission_id) REFERENCES commissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payouts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payout_no VARCHAR(30) NOT NULL,
  party_type ENUM('dsa','dealer','distributor','employee','team_leader','branch') NOT NULL,
  party_id INT UNSIGNED NOT NULL,
  party_name VARCHAR(190) NOT NULL,
  period_from DATE NULL,
  period_to DATE NULL,
  gross_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  tds_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  adjustments DECIMAL(14,2) NOT NULL DEFAULT 0,
  net_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  status ENUM('draft','pending_approval','approved','paid','cancelled') NOT NULL DEFAULT 'draft',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  paid_at DATE NULL,
  payment_mode ENUM('neft','rtgs','imps','upi','cheque','cash','other') NULL,
  payment_reference VARCHAR(100) NULL,
  proof_file_id BIGINT UNSIGNED NULL,
  cancel_reason VARCHAR(500) NULL,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payout_no (payout_no),
  UNIQUE KEY uq_payout_payment_ref (party_type, payment_reference),
  KEY idx_payout_party (party_type, party_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A commission can be in at most one active payout: active_key = commission_id while active, NULL when released.
CREATE TABLE IF NOT EXISTS payout_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payout_id INT UNSIGNED NOT NULL,
  commission_id INT UNSIGNED NOT NULL,
  active_key INT UNSIGNED NULL,
  gross_amount DECIMAL(14,2) NOT NULL,
  tds_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  adjustments DECIMAL(14,2) NOT NULL DEFAULT 0,
  net_amount DECIMAL(14,2) NOT NULL,
  UNIQUE KEY uq_payout_item_active (active_key),
  KEY idx_pitem_payout (payout_id),
  CONSTRAINT fk_pitem_payout FOREIGN KEY (payout_id) REFERENCES payouts(id),
  CONSTRAINT fk_pitem_comm FOREIGN KEY (commission_id) REFERENCES commissions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expense_categories (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  code VARCHAR(30) NOT NULL,
  monthly_limit DECIMAL(12,2) NULL,
  requires_receipt TINYINT(1) NOT NULL DEFAULT 1,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_expcat_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expense_no VARCHAR(30) NOT NULL,
  expense_type ENUM('employee_claim','company') NOT NULL DEFAULT 'employee_claim',
  employee_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  category_id INT UNSIGNED NOT NULL,
  expense_date DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  vendor VARCHAR(150) NULL,
  description VARCHAR(1000) NOT NULL,
  receipt_file_id BIGINT UNSIGNED NULL,
  status ENUM('draft','submitted','manager_approved','accounts_approved','rejected','paid','cancelled') NOT NULL DEFAULT 'submitted',
  manager_user_id INT UNSIGNED NULL,
  manager_action_at DATETIME NULL,
  manager_remarks VARCHAR(500) NULL,
  accounts_user_id INT UNSIGNED NULL,
  accounts_action_at DATETIME NULL,
  accounts_remarks VARCHAR(500) NULL,
  rejection_reason VARCHAR(500) NULL,
  payment_mode ENUM('payroll','direct') NULL,
  payment_reference VARCHAR(100) NULL,
  paid_at DATE NULL,
  payroll_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_expense_no (expense_no),
  KEY idx_exp_emp (employee_id, status),
  KEY idx_exp_branch (branch_id, expense_date),
  KEY idx_exp_status (status),
  CONSTRAINT fk_exp_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_exp_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_exp_cat FOREIGN KEY (category_id) REFERENCES expense_categories(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reimbursements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expense_id INT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  mode ENUM('payroll','direct') NOT NULL,
  payroll_id INT UNSIGNED NULL,
  payment_reference VARCHAR(100) NULL,
  paid_at DATE NULL,
  status ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_reimb_expense (expense_id),
  KEY idx_reimb_emp (employee_id, status),
  CONSTRAINT fk_reimb_exp FOREIGN KEY (expense_id) REFERENCES expenses(id),
  CONSTRAINT fk_reimb_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_no VARCHAR(30) NOT NULL,
  title VARCHAR(190) NOT NULL,
  description TEXT NULL,
  category VARCHAR(60) NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  status ENUM('todo','in_progress','review','done','cancelled') NOT NULL DEFAULT 'todo',
  due_at DATETIME NULL,
  reminder_at DATETIME NULL,
  reminded_at DATETIME NULL,
  assigned_to INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  parent_id INT UNSIGNED NULL,
  related_type ENUM('employee','lead','loan_application','customer','dealer','dsa') NULL,
  related_id INT UNSIGNED NULL,
  completed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_task_no (task_no),
  KEY idx_task_assigned (assigned_to, status),
  KEY idx_task_due (due_at, status),
  KEY idx_task_related (related_type, related_id),
  CONSTRAINT fk_task_user FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_task_parent FOREIGN KEY (parent_id) REFERENCES tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_task_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_participants (
  task_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (task_id, user_id),
  CONSTRAINT fk_tp_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_tp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_checklist_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id INT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  is_done TINYINT(1) NOT NULL DEFAULT 0,
  done_by INT UNSIGNED NULL,
  done_at DATETIME NULL,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  CONSTRAINT fk_tci_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_comments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY idx_tc_task (task_id, created_at),
  CONSTRAINT fk_tcm_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS task_attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  task_id INT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_ta_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_ta_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
