-- 002_hrms: employees, documents, shifts, attendance, leave, payroll, recruitment, performance, self-service
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS document_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  code VARCHAR(40) NOT NULL,
  category ENUM('kyc','income','vehicle','loan','employee','partner','other') NOT NULL DEFAULT 'other',
  applies_to ENUM('customer','employee','partner','any') NOT NULL DEFAULT 'any',
  is_sensitive TINYINT(1) NOT NULL DEFAULT 0,
  has_expiry TINYINT(1) NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doctype_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shifts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  code VARCHAR(20) NOT NULL,
  type ENUM('general','morning','evening','night','flexible','custom') NOT NULL DEFAULT 'general',
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  break_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  full_day_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 480,
  half_day_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 240,
  overtime_after_minutes SMALLINT UNSIGNED NULL,
  weekly_offs VARCHAR(20) NOT NULL DEFAULT '0' COMMENT 'comma separated ISO weekday numbers, 0=Sunday',
  is_flexible TINYINT(1) NOT NULL DEFAULT 0,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_shift_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_code VARCHAR(30) NOT NULL,
  user_id INT UNSIGNED NULL,
  first_name VARCHAR(80) NOT NULL,
  last_name VARCHAR(80) NULL,
  photo_file_id BIGINT UNSIGNED NULL,
  gender ENUM('male','female','other','undisclosed') NULL,
  dob DATE NULL,
  marital_status ENUM('single','married','other') NULL,
  blood_group VARCHAR(5) NULL,
  personal_email VARCHAR(190) NULL,
  work_email VARCHAR(190) NULL,
  mobile VARCHAR(15) NOT NULL,
  alt_mobile VARCHAR(15) NULL,
  emergency_contact_name VARCHAR(120) NULL,
  emergency_contact_relation VARCHAR(60) NULL,
  emergency_contact_phone VARCHAR(15) NULL,
  current_address VARCHAR(500) NULL,
  permanent_address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  joining_date DATE NOT NULL,
  department_id INT UNSIGNED NULL,
  designation_id INT UNSIGNED NULL,
  reporting_manager_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  shift_id INT UNSIGNED NULL,
  employment_type ENUM('full_time','part_time','contract','intern','consultant') NOT NULL DEFAULT 'full_time',
  work_mode ENUM('office','field','remote','hybrid') NOT NULL DEFAULT 'office',
  probation_months TINYINT UNSIGNED NULL,
  probation_end_date DATE NULL,
  confirmation_date DATE NULL,
  status ENUM('onboarding','probation','active','notice','resigned','terminated','exited','inactive') NOT NULL DEFAULT 'onboarding',
  exit_date DATE NULL,
  exit_reason VARCHAR(500) NULL,
  pan_enc VARCHAR(255) NULL,
  pan_last4 VARCHAR(4) NULL,
  bank_name VARCHAR(120) NULL,
  bank_account_enc VARCHAR(255) NULL,
  bank_account_last4 VARCHAR(4) NULL,
  bank_ifsc VARCHAR(11) NULL,
  uan VARCHAR(20) NULL,
  esi_number VARCHAR(20) NULL,
  pt_state VARCHAR(60) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_employee_code (employee_code),
  UNIQUE KEY uq_employee_user (user_id),
  KEY idx_emp_branch (branch_id, status),
  KEY idx_emp_manager (reporting_manager_id),
  KEY idx_emp_dept (department_id),
  KEY idx_emp_mobile (mobile),
  CONSTRAINT fk_emp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_desig FOREIGN KEY (designation_id) REFERENCES designations(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_manager FOREIGN KEY (reporting_manager_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_shift FOREIGN KEY (shift_id) REFERENCES shifts(id) ON DELETE SET NULL,
  CONSTRAINT fk_emp_photo FOREIGN KEY (photo_file_id) REFERENCES files(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_qualifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  qualification VARCHAR(120) NOT NULL,
  institution VARCHAR(190) NULL,
  passing_year SMALLINT UNSIGNED NULL,
  grade VARCHAR(30) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_eq_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_experience (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  company VARCHAR(190) NOT NULL,
  designation VARCHAR(120) NULL,
  from_date DATE NULL,
  to_date DATE NULL,
  remarks VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ex_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  document_type_id INT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NULL,
  version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  status ENUM('pending','verified','rejected','expired') NOT NULL DEFAULT 'pending',
  expiry_date DATE NULL,
  verified_by INT UNSIGNED NULL,
  verified_at DATETIME NULL,
  remarks VARCHAR(500) NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_ed_emp (employee_id, document_type_id),
  CONSTRAINT fk_ed_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_ed_type FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  CONSTRAINT fk_ed_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  event_type ENUM('joined','onboarding','confirmed','promoted','transferred','salary_revised','resigned','terminated','exited','status_change','document','note','probation_extended','role_change') NOT NULL,
  title VARCHAR(190) NOT NULL,
  details VARCHAR(1000) NULL,
  from_value VARCHAR(190) NULL,
  to_value VARCHAR(190) NULL,
  effective_date DATE NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ee_emp (employee_id, created_at),
  CONSTRAINT fk_ee_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_exits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  exit_type ENUM('resignation','termination','retirement','absconding','contract_end') NOT NULL,
  notice_date DATE NOT NULL,
  last_working_day DATE NULL,
  reason VARCHAR(1000) NULL,
  status ENUM('requested','approved','rejected','completed','withdrawn') NOT NULL DEFAULT 'requested',
  clearance_notes VARCHAR(1000) NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_exit_emp (employee_id),
  CONSTRAINT fk_exit_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS onboarding_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(190) NOT NULL,
  category ENUM('documents','it','hr','finance','training','other') NOT NULL DEFAULT 'hr',
  sort_order SMALLINT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_onboarding (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  status ENUM('pending','done','not_applicable') NOT NULL DEFAULT 'pending',
  completed_by INT UNSIGNED NULL,
  completed_at DATETIME NULL,
  remarks VARCHAR(255) NULL,
  UNIQUE KEY uq_onb (employee_id, item_id),
  CONSTRAINT fk_onb_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_onb_item FOREIGN KEY (item_id) REFERENCES onboarding_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shift_assignments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  shift_id INT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  notes VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sa_emp (employee_id, effective_from),
  CONSTRAINT fk_sa_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_sa_shift FOREIGN KEY (shift_id) REFERENCES shifts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shift_change_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  from_shift_id INT UNSIGNED NULL,
  to_shift_id INT UNSIGNED NOT NULL,
  date_from DATE NOT NULL,
  date_to DATE NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_remarks VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_scr_emp (employee_id, status),
  CONSTRAINT fk_scr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_scr_to FOREIGN KEY (to_shift_id) REFERENCES shifts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS holidays (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  date DATE NOT NULL,
  branch_id INT UNSIGNED NULL COMMENT 'NULL = all branches',
  type ENUM('public','optional','company') NOT NULL DEFAULT 'public',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_holiday_date (date, branch_id),
  CONSTRAINT fk_holiday_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  date DATE NOT NULL,
  shift_id INT UNSIGNED NULL,
  check_in_at DATETIME NULL,
  check_out_at DATETIME NULL,
  check_in_lat DECIMAL(10,7) NULL,
  check_in_lng DECIMAL(10,7) NULL,
  check_out_lat DECIMAL(10,7) NULL,
  check_out_lng DECIMAL(10,7) NULL,
  check_in_ip VARCHAR(45) NULL,
  check_out_ip VARCHAR(45) NULL,
  distance_m INT UNSIGNED NULL,
  mode ENUM('office','wfh','field') NOT NULL DEFAULT 'office',
  break_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  worked_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  late_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  early_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  overtime_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('present','absent','half_day','leave','holiday','weekly_off','on_duty') NOT NULL DEFAULT 'present',
  is_late TINYINT(1) NOT NULL DEFAULT 0,
  source ENUM('self','manual','correction','system','leave') NOT NULL DEFAULT 'self',
  remarks VARCHAR(500) NULL,
  marked_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_att_emp_date (employee_id, date),
  KEY idx_att_date (date, status),
  CONSTRAINT fk_att_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_att_shift FOREIGN KEY (shift_id) REFERENCES shifts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_breaks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attendance_id BIGINT UNSIGNED NOT NULL,
  start_at DATETIME NOT NULL,
  end_at DATETIME NULL,
  KEY idx_ab_att (attendance_id),
  CONSTRAINT fk_ab_att FOREIGN KEY (attendance_id) REFERENCES attendance(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_corrections (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  attendance_id BIGINT UNSIGNED NULL,
  date DATE NOT NULL,
  requested_check_in DATETIME NULL,
  requested_check_out DATETIME NULL,
  requested_status ENUM('present','half_day','on_duty','absent') NOT NULL DEFAULT 'present',
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  reviewed_by INT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_remarks VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ac_emp (employee_id, status),
  CONSTRAINT fk_ac_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_ac_att FOREIGN KEY (attendance_id) REFERENCES attendance(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  code VARCHAR(20) NOT NULL,
  is_paid TINYINT(1) NOT NULL DEFAULT 1,
  annual_quota DECIMAL(5,2) NOT NULL DEFAULT 0,
  accrual ENUM('annual','monthly','none') NOT NULL DEFAULT 'annual',
  carry_forward TINYINT(1) NOT NULL DEFAULT 0,
  max_carry_forward DECIMAL(5,2) NULL,
  allow_half_day TINYINT(1) NOT NULL DEFAULT 1,
  allow_negative TINYINT(1) NOT NULL DEFAULT 0,
  attachment_after_days DECIMAL(4,1) NULL COMMENT 'attachment mandatory when days exceed this',
  min_notice_days SMALLINT UNSIGNED NULL,
  gender_restriction ENUM('any','female','male') NOT NULL DEFAULT 'any',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_leave_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_balances (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  leave_type_id INT UNSIGNED NOT NULL,
  fy_start_year SMALLINT UNSIGNED NOT NULL,
  opening DECIMAL(6,2) NOT NULL DEFAULT 0,
  accrued DECIMAL(6,2) NOT NULL DEFAULT 0,
  carried_forward DECIMAL(6,2) NOT NULL DEFAULT 0,
  adjusted DECIMAL(6,2) NOT NULL DEFAULT 0,
  used DECIMAL(6,2) NOT NULL DEFAULT 0,
  last_accrual_month CHAR(7) NULL,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_lb (employee_id, leave_type_id, fy_start_year),
  CONSTRAINT fk_lb_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_lb_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  leave_type_id INT UNSIGNED NOT NULL,
  from_date DATE NOT NULL,
  to_date DATE NOT NULL,
  from_session ENUM('full','second_half') NOT NULL DEFAULT 'full',
  to_session ENUM('full','first_half') NOT NULL DEFAULT 'full',
  days DECIMAL(5,2) NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  attachment_file_id BIGINT UNSIGNED NULL,
  status ENUM('pending','approved','rejected','cancelled','cancel_requested') NOT NULL DEFAULT 'pending',
  approver_id INT UNSIGNED NULL,
  actioned_by INT UNSIGNED NULL,
  actioned_at DATETIME NULL,
  rejection_reason VARCHAR(500) NULL,
  cancel_reason VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_lr_emp (employee_id, status),
  KEY idx_lr_dates (from_date, to_date),
  CONSTRAINT fk_lr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_lr_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  leave_type_id INT UNSIGNED NOT NULL,
  fy_start_year SMALLINT UNSIGNED NOT NULL,
  change_days DECIMAL(6,2) NOT NULL,
  entry_type ENUM('opening','accrual','carry_forward','adjustment','used','reversal') NOT NULL,
  reason VARCHAR(255) NULL,
  leave_request_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ll_emp (employee_id, leave_type_id, fy_start_year),
  CONSTRAINT fk_lled_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_salary_structures (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  ctc_annual DECIMAL(14,2) NULL,
  basic DECIMAL(12,2) NOT NULL DEFAULT 0,
  hra DECIMAL(12,2) NOT NULL DEFAULT 0,
  conveyance DECIMAL(12,2) NOT NULL DEFAULT 0,
  special_allowance DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_earnings DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_deductions DECIMAL(12,2) NOT NULL DEFAULT 0,
  pf_applicable TINYINT(1) NOT NULL DEFAULT 0,
  esi_applicable TINYINT(1) NOT NULL DEFAULT 0,
  pt_applicable TINYINT(1) NOT NULL DEFAULT 0,
  tds_monthly DECIMAL(12,2) NOT NULL DEFAULT 0,
  overtime_hourly_rate DECIMAL(10,2) NULL,
  notes VARCHAR(500) NULL,
  status ENUM('active','superseded') NOT NULL DEFAULT 'active',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ess_emp (employee_id, effective_from),
  CONSTRAINT fk_ess_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Statutory rules are maintained by HR/accounts with effective dates; nothing is hard-coded.
CREATE TABLE IF NOT EXISTS statutory_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rule_type ENUM('pf','esi','pt') NOT NULL,
  name VARCHAR(120) NOT NULL,
  state VARCHAR(60) NULL COMMENT 'PT state; NULL = all states',
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  employee_rate DECIMAL(6,3) NULL COMMENT 'percent',
  employer_rate DECIMAL(6,3) NULL COMMENT 'percent',
  wage_ceiling DECIMAL(12,2) NULL COMMENT 'PF wage ceiling / ESI eligibility threshold on gross',
  wage_base ENUM('basic','gross') NOT NULL DEFAULT 'basic',
  notes VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sr_type (rule_type, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pt_slabs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  statutory_rule_id INT UNSIGNED NOT NULL,
  min_gross DECIMAL(12,2) NOT NULL DEFAULT 0,
  max_gross DECIMAL(12,2) NULL,
  amount DECIMAL(10,2) NOT NULL,
  month TINYINT UNSIGNED NULL COMMENT 'apply only in this calendar month (1-12); NULL = every month',
  gender ENUM('any','female','male') NOT NULL DEFAULT 'any',
  CONSTRAINT fk_pt_rule FOREIGN KEY (statutory_rule_id) REFERENCES statutory_rules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salary_advances (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  advance_type ENUM('advance','loan') NOT NULL DEFAULT 'advance',
  amount DECIMAL(12,2) NOT NULL,
  issued_on DATE NOT NULL,
  monthly_recovery DECIMAL(12,2) NOT NULL,
  recovered_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  recovery_start_month DATE NOT NULL,
  status ENUM('active','closed','cancelled') NOT NULL DEFAULT 'active',
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_adv_emp (employee_id, status),
  CONSTRAINT fk_adv_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_adjustments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  month DATE NOT NULL COMMENT 'first day of payroll month',
  type ENUM('performance_incentive','sales_incentive','bonus','overtime','other_earning','other_deduction') NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  description VARCHAR(255) NOT NULL,
  status ENUM('pending','applied','cancelled') NOT NULL DEFAULT 'pending',
  payroll_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_padj (employee_id, month, status),
  CONSTRAINT fk_padj_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_runs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  month DATE NOT NULL,
  branch_key INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = all branches',
  status ENUM('draft','approved','locked','paid','cancelled') NOT NULL DEFAULT 'draft',
  employee_count INT UNSIGNED NOT NULL DEFAULT 0,
  total_gross DECIMAL(16,2) NOT NULL DEFAULT 0,
  total_deductions DECIMAL(16,2) NOT NULL DEFAULT 0,
  total_net DECIMAL(16,2) NOT NULL DEFAULT 0,
  total_employer_contrib DECIMAL(16,2) NOT NULL DEFAULT 0,
  notes VARCHAR(500) NULL,
  generated_by INT UNSIGNED NULL,
  generated_at DATETIME NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  locked_by INT UNSIGNED NULL,
  locked_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_run_month_branch (month, branch_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payroll_run_id INT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NOT NULL,
  salary_structure_id INT UNSIGNED NULL,
  month DATE NOT NULL,
  days_in_month TINYINT UNSIGNED NOT NULL,
  paid_days DECIMAL(5,2) NOT NULL,
  lop_days DECIMAL(5,2) NOT NULL DEFAULT 0,
  present_days DECIMAL(5,2) NOT NULL DEFAULT 0,
  leave_days DECIMAL(5,2) NOT NULL DEFAULT 0,
  holidays TINYINT UNSIGNED NOT NULL DEFAULT 0,
  weekly_offs TINYINT UNSIGNED NOT NULL DEFAULT 0,
  overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  basic DECIMAL(12,2) NOT NULL DEFAULT 0,
  hra DECIMAL(12,2) NOT NULL DEFAULT 0,
  conveyance DECIMAL(12,2) NOT NULL DEFAULT 0,
  special_allowance DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_earnings DECIMAL(12,2) NOT NULL DEFAULT 0,
  overtime_pay DECIMAL(12,2) NOT NULL DEFAULT 0,
  incentives DECIMAL(12,2) NOT NULL DEFAULT 0,
  bonus DECIMAL(12,2) NOT NULL DEFAULT 0,
  reimbursements DECIMAL(12,2) NOT NULL DEFAULT 0,
  gross_earnings DECIMAL(12,2) NOT NULL DEFAULT 0,
  pf_employee DECIMAL(12,2) NOT NULL DEFAULT 0,
  esi_employee DECIMAL(12,2) NOT NULL DEFAULT 0,
  professional_tax DECIMAL(12,2) NOT NULL DEFAULT 0,
  tds DECIMAL(12,2) NOT NULL DEFAULT 0,
  advance_recovery DECIMAL(12,2) NOT NULL DEFAULT 0,
  loan_recovery DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_deductions DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_deductions DECIMAL(12,2) NOT NULL DEFAULT 0,
  net_pay DECIMAL(12,2) NOT NULL DEFAULT 0,
  pf_employer DECIMAL(12,2) NOT NULL DEFAULT 0,
  esi_employer DECIMAL(12,2) NOT NULL DEFAULT 0,
  rules_snapshot TEXT NULL COMMENT 'statutory rule ids/rates used, for audit',
  payment_status ENUM('pending','paid','on_hold') NOT NULL DEFAULT 'pending',
  payment_reference VARCHAR(100) NULL,
  payment_date DATE NULL,
  bank_account_last4 VARCHAR(4) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payroll_run_emp (payroll_run_id, employee_id),
  KEY idx_payroll_emp (employee_id, month),
  CONSTRAINT fk_pay_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_pay_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payroll_id INT UNSIGNED NOT NULL,
  item_type ENUM('earning','deduction','employer') NOT NULL,
  code VARCHAR(40) NOT NULL,
  label VARCHAR(120) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  source_type VARCHAR(40) NULL,
  source_id INT UNSIGNED NULL,
  KEY idx_pi_payroll (payroll_id),
  CONSTRAINT fk_pi_payroll FOREIGN KEY (payroll_id) REFERENCES payroll(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payslips (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payroll_id INT UNSIGNED NOT NULL,
  payslip_no VARCHAR(40) NOT NULL,
  file_id BIGINT UNSIGNED NULL,
  generated_at DATETIME NOT NULL,
  emailed_at DATETIME NULL,
  UNIQUE KEY uq_payslip_no (payslip_no),
  UNIQUE KEY uq_payslip_payroll (payroll_id),
  CONSTRAINT fk_ps_payroll FOREIGN KEY (payroll_id) REFERENCES payroll(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recruitment_jobs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_code VARCHAR(30) NOT NULL,
  title VARCHAR(150) NOT NULL,
  department_id INT UNSIGNED NULL,
  designation_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  openings SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  employment_type ENUM('full_time','part_time','contract','intern','consultant') NOT NULL DEFAULT 'full_time',
  experience_min DECIMAL(4,1) NULL,
  experience_max DECIMAL(4,1) NULL,
  salary_min DECIMAL(12,2) NULL,
  salary_max DECIMAL(12,2) NULL,
  description TEXT NULL,
  requirements TEXT NULL,
  status ENUM('draft','open','on_hold','closed') NOT NULL DEFAULT 'draft',
  posted_on DATE NULL,
  closes_on DATE NULL,
  hiring_manager_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_job_code (job_code),
  CONSTRAINT fk_job_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  CONSTRAINT fk_job_desig FOREIGN KEY (designation_id) REFERENCES designations(id) ON DELETE SET NULL,
  CONSTRAINT fk_job_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS candidates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id INT UNSIGNED NULL,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NULL,
  mobile VARCHAR(15) NOT NULL,
  city VARCHAR(80) NULL,
  current_company VARCHAR(190) NULL,
  experience_years DECIMAL(4,1) NULL,
  current_ctc DECIMAL(12,2) NULL,
  expected_ctc DECIMAL(12,2) NULL,
  notice_days SMALLINT UNSIGNED NULL,
  source VARCHAR(60) NULL,
  resume_file_id BIGINT UNSIGNED NULL,
  stage ENUM('applied','screening','shortlisted','interview','selected','offered','hired','rejected','withdrawn') NOT NULL DEFAULT 'applied',
  rating TINYINT UNSIGNED NULL,
  rejection_reason VARCHAR(500) NULL,
  notes TEXT NULL,
  offered_ctc DECIMAL(12,2) NULL,
  expected_joining_date DATE NULL,
  employee_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_cand_job (job_id, stage),
  KEY idx_cand_mobile (mobile),
  CONSTRAINT fk_cand_job FOREIGN KEY (job_id) REFERENCES recruitment_jobs(id) ON DELETE SET NULL,
  CONSTRAINT fk_cand_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS interviews (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  candidate_id INT UNSIGNED NOT NULL,
  round_name VARCHAR(80) NOT NULL,
  scheduled_at DATETIME NOT NULL,
  mode ENUM('in_person','phone','video') NOT NULL DEFAULT 'in_person',
  interviewer_id INT UNSIGNED NULL,
  location VARCHAR(255) NULL,
  status ENUM('scheduled','completed','cancelled','no_show') NOT NULL DEFAULT 'scheduled',
  rating TINYINT UNSIGNED NULL,
  recommendation ENUM('strong_yes','yes','maybe','no') NULL,
  feedback TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_int_cand (candidate_id),
  KEY idx_int_when (scheduled_at),
  CONSTRAINT fk_int_cand FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE,
  CONSTRAINT fk_int_user FOREIGN KEY (interviewer_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS letter_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type ENUM('offer','appointment','experience','relieving','salary_certificate','other') NOT NULL,
  name VARCHAR(120) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS generated_letters (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  letter_no VARCHAR(40) NOT NULL,
  template_id INT UNSIGNED NULL,
  type VARCHAR(30) NOT NULL,
  employee_id INT UNSIGNED NULL,
  candidate_id INT UNSIGNED NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  generated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_letter_no (letter_no),
  CONSTRAINT fk_gl_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_gl_cand FOREIGN KEY (candidate_id) REFERENCES candidates(id) ON DELETE CASCADE,
  CONSTRAINT fk_gl_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kpis (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  code VARCHAR(40) NOT NULL,
  metric ENUM('leads_created','leads_converted','applications_created','applications_submitted','disbursement_count','disbursement_amount','followups_completed','manual') NOT NULL DEFAULT 'manual',
  unit ENUM('count','amount','percent') NOT NULL DEFAULT 'count',
  description VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_kpi_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS targets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assignee_type ENUM('employee','branch','dsa','dealer') NOT NULL DEFAULT 'employee',
  employee_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  dsa_partner_id INT UNSIGNED NULL,
  dealer_id INT UNSIGNED NULL,
  kpi_id INT UNSIGNED NOT NULL,
  period_type ENUM('monthly','quarterly','annual') NOT NULL DEFAULT 'monthly',
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  target_value DECIMAL(16,2) NOT NULL,
  manual_achieved DECIMAL(16,2) NULL,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_target_emp (employee_id, period_start),
  KEY idx_target_branch (branch_id, period_start),
  CONSTRAINT fk_target_kpi FOREIGN KEY (kpi_id) REFERENCES kpis(id),
  CONSTRAINT fk_target_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_target_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS goals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope ENUM('individual','team') NOT NULL DEFAULT 'individual',
  employee_id INT UNSIGNED NULL COMMENT 'owner (individual) or team lead (team)',
  department_id INT UNSIGNED NULL,
  title VARCHAR(190) NOT NULL,
  description VARCHAR(1000) NULL,
  start_date DATE NULL,
  due_date DATE NULL,
  progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('not_started','in_progress','completed','cancelled') NOT NULL DEFAULT 'not_started',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_goal_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS performance_reviews (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  reviewer_employee_id INT UNSIGNED NULL,
  period_label VARCHAR(40) NOT NULL,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  self_assessment TEXT NULL,
  self_rating DECIMAL(3,1) NULL,
  manager_feedback TEXT NULL,
  manager_rating DECIMAL(3,1) NULL,
  final_rating DECIMAL(3,1) NULL,
  incentive_eligible TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('draft','self_review','manager_review','completed') NOT NULL DEFAULT 'self_review',
  completed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_pr_emp (employee_id),
  CONSTRAINT fk_pr_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_pr_reviewer FOREIGN KEY (reviewer_employee_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pips (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  objectives TEXT NOT NULL,
  support_plan TEXT NULL,
  status ENUM('active','extended','completed','failed','cancelled') NOT NULL DEFAULT 'active',
  outcome_notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pip_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_no VARCHAR(30) NOT NULL,
  employee_id INT UNSIGNED NOT NULL,
  category ENUM('payroll','attendance','leave','documents','it','policy','grievance','other') NOT NULL DEFAULT 'other',
  subject VARCHAR(190) NOT NULL,
  description TEXT NOT NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  status ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
  assigned_to INT UNSIGNED NULL,
  resolution TEXT NULL,
  resolved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ticket_no (ticket_no),
  KEY idx_ticket_emp (employee_id, status),
  CONSTRAINT fk_ticket_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_comments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_tc_ticket FOREIGN KEY (ticket_id) REFERENCES hr_tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_policies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(190) NOT NULL,
  category VARCHAR(60) NULL,
  summary VARCHAR(1000) NULL,
  file_id BIGINT UNSIGNED NULL,
  version VARCHAR(20) NULL,
  effective_date DATE NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE branches ADD CONSTRAINT fk_branch_manager FOREIGN KEY (manager_employee_id) REFERENCES employees(id) ON DELETE SET NULL;
ALTER TABLE departments ADD CONSTRAINT fk_department_head FOREIGN KEY (head_employee_id) REFERENCES employees(id) ON DELETE SET NULL;

SET FOREIGN_KEY_CHECKS = 1;
