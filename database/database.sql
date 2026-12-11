-- Carzenx Business Suite - complete schema (generated from database/migrations/*.sql)
-- Alternative to the web installer's automatic migration step:
--   1. Import this file into the EMPTY database with phpMyAdmin.
--   2. Run the web installer (/install). It detects the applied migrations, seeds the
--      configuration (roles, permissions, workflow, master lists) and creates the Super Admin.
-- No business data is contained in this file.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS migrations (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(190) NOT NULL, batch INT UNSIGNED NOT NULL, ran_at DATETIME NOT NULL, UNIQUE KEY uq_migration (migration)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== 001_core.sql =====
-- 001_core: settings, organisation, identity, RBAC, security, notifications, files, API
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS system_settings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(120) NOT NULL,
  value TEXT NULL,
  `group` VARCHAR(40) NOT NULL DEFAULT 'general',
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL,
  UNIQUE KEY uq_settings_key (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sequences (
  name VARCHAR(40) NOT NULL,
  period VARCHAR(20) NOT NULL,
  next_value INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (name, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS files (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  disk_path VARCHAR(255) NOT NULL,
  original_name VARCHAR(190) NOT NULL,
  mime VARCHAR(120) NOT NULL,
  size INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NULL,
  area VARCHAR(40) NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_files_area (area)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_policies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  allow_wfh TINYINT(1) NOT NULL DEFAULT 0,
  allow_field TINYINT(1) NOT NULL DEFAULT 1,
  require_gps TINYINT(1) NOT NULL DEFAULT 0,
  geofence_enabled TINYINT(1) NOT NULL DEFAULT 0,
  geofence_radius_m INT UNSIGNED NULL,
  late_grace_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  half_day_late_minutes INT UNSIGNED NULL COMMENT 'arrivals later than this become half day',
  early_leave_grace_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  min_minutes_full_day INT UNSIGNED NULL,
  min_minutes_half_day INT UNSIGNED NULL,
  overtime_enabled TINYINT(1) NOT NULL DEFAULT 0,
  allow_self_checkin TINYINT(1) NOT NULL DEFAULT 1,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(120) NOT NULL,
  type ENUM('head_office','regional_office','branch') NOT NULL DEFAULT 'branch',
  parent_id INT UNSIGNED NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  phone VARCHAR(20) NULL,
  email VARCHAR(190) NULL,
  manager_employee_id INT UNSIGNED NULL,
  attendance_policy_id INT UNSIGNED NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  geofence_radius_m INT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_branch_code (code),
  KEY idx_branch_parent (parent_id),
  CONSTRAINT fk_branch_parent FOREIGN KEY (parent_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_branch_policy FOREIGN KEY (attendance_policy_id) REFERENCES attendance_policies(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  code VARCHAR(20) NULL,
  parent_id INT UNSIGNED NULL,
  head_employee_id INT UNSIGNED NULL,
  description VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_department_name (name),
  CONSTRAINT fk_department_parent FOREIGN KEY (parent_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS designations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  department_id INT UNSIGNED NULL,
  level SMALLINT UNSIGNED NULL,
  description VARCHAR(500) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_designation_dept (department_id),
  CONSTRAINT fk_designation_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  slug VARCHAR(60) NOT NULL,
  description VARCHAR(255) NULL,
  data_scope ENUM('own','team','branch','company') NOT NULL DEFAULT 'own',
  portal ENUM('staff','dsa','dealer') NOT NULL DEFAULT 'staff',
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_role_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `key` VARCHAR(80) NOT NULL,
  module VARCHAR(40) NOT NULL,
  action VARCHAR(40) NOT NULL,
  label VARCHAR(150) NOT NULL,
  UNIQUE KEY uq_permission_key (`key`),
  KEY idx_permission_module (module)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  mobile VARCHAR(15) NULL,
  password_hash VARCHAR(255) NOT NULL,
  status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active',
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login_at DATETIME NULL,
  last_login_ip VARCHAR(45) NULL,
  email_otp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  theme ENUM('light','dark','system') NOT NULL DEFAULT 'light',
  branch_id INT UNSIGNED NULL,
  dsa_partner_id INT UNSIGNED NULL,
  dealer_id INT UNSIGNED NULL,
  password_changed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_user_email (email),
  KEY idx_user_branch (branch_id),
  CONSTRAINT fk_user_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_roles (
  user_id INT UNSIGNED NOT NULL,
  role_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, role_id),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ur_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_branches (
  user_id INT UNSIGNED NOT NULL,
  branch_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, branch_id),
  CONSTRAINT fk_ub_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ub_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_sessions (
  id CHAR(40) NOT NULL PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  last_activity DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  KEY idx_us_user (user_id, revoked_at),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  email VARCHAR(190) NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  status ENUM('success','failed','locked','logout','otp_sent','otp_failed') NOT NULL,
  reason VARCHAR(60) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_ll_user (user_id, created_at),
  KEY idx_ll_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_pr_token (token_hash),
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_otps (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  code_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_otp_user (user_id),
  CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  `key` CHAR(64) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  window_start DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  role VARCHAR(190) NULL,
  action VARCHAR(60) NOT NULL,
  module VARCHAR(60) NOT NULL,
  record_id BIGINT UNSIGNED NULL,
  old_values TEXT NULL,
  new_values TEXT NULL,
  note VARCHAR(500) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_audit_module (module, record_id),
  KEY idx_audit_user (user_id, created_at),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  title VARCHAR(190) NOT NULL,
  body VARCHAR(1000) NULL,
  link VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY idx_notif_user (user_id, is_read, id),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notification_preferences (
  user_id INT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  in_app TINYINT(1) NOT NULL DEFAULT 1,
  email TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, type),
  CONSTRAINT fk_np_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(190) NOT NULL,
  subject VARCHAR(250) NOT NULL,
  body_html MEDIUMTEXT NOT NULL,
  status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  KEY idx_eq_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(190) NOT NULL,
  body TEXT NOT NULL,
  audience ENUM('all','role','branch','department') NOT NULL DEFAULT 'all',
  role_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  department_id INT UNSIGNED NULL,
  publish_at DATETIME NOT NULL,
  expires_at DATETIME NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_ann_publish (publish_at),
  CONSTRAINT fk_ann_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE SET NULL,
  CONSTRAINT fk_ann_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_ann_dept FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcement_reads (
  announcement_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  read_at DATETIME NOT NULL,
  PRIMARY KEY (announcement_id, user_id),
  CONSTRAINT fk_ar_ann FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
  CONSTRAINT fk_ar_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saved_filters (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  module VARCHAR(60) NOT NULL,
  name VARCHAR(80) NOT NULL,
  query_string VARCHAR(1000) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sf_user (user_id, module),
  CONSTRAINT fk_sf_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recent_records (
  user_id INT UNSIGNED NOT NULL,
  module VARCHAR(60) NOT NULL,
  record_id BIGINT UNSIGNED NOT NULL,
  label VARCHAR(190) NOT NULL,
  url VARCHAR(255) NOT NULL,
  viewed_at DATETIME NOT NULL,
  PRIMARY KEY (user_id, module, record_id),
  KEY idx_rr_user (user_id, viewed_at),
  CONSTRAINT fk_rr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_keys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  key_prefix CHAR(8) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  scopes VARCHAR(255) NOT NULL DEFAULT 'leads:create',
  default_branch_id INT UNSIGNED NULL,
  default_source_id INT UNSIGNED NULL,
  allowed_ips VARCHAR(500) NULL,
  rate_limit_per_minute SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_used_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_api_key_hash (key_hash),
  KEY idx_api_prefix (key_prefix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  api_key_id INT UNSIGNED NULL,
  endpoint VARCHAR(120) NOT NULL,
  method VARCHAR(10) NOT NULL,
  ip VARCHAR(45) NULL,
  status_code SMALLINT UNSIGNED NOT NULL,
  request_summary VARCHAR(1000) NULL,
  response_summary VARCHAR(1000) NULL,
  duration_ms INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_api_logs_key (api_key_id, created_at),
  KEY idx_api_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS backups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type ENUM('database','documents','full') NOT NULL,
  file_name VARCHAR(190) NOT NULL,
  size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NULL,
  status ENUM('running','completed','failed','deleted') NOT NULL DEFAULT 'running',
  trigger_type ENUM('manual','cron') NOT NULL DEFAULT 'manual',
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  completed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cron_runs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job VARCHAR(60) NOT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  status ENUM('running','ok','failed') NOT NULL DEFAULT 'running',
  output VARCHAR(1000) NULL,
  KEY idx_cron_job (job, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
INSERT IGNORE INTO migrations (migration, batch, ran_at) VALUES ('001_core.sql', 1, NOW());

-- ===== 002_hrms.sql =====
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
INSERT IGNORE INTO migrations (migration, batch, ran_at) VALUES ('002_hrms.sql', 1, NOW());

-- ===== 003_crm.sql =====
-- 003_crm: partners, customers, leads, loan products/applications, bank submissions, documents, follow-ups, RTO
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS workflow_stages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entity ENUM('lead','application') NOT NULL,
  code VARCHAR(40) NOT NULL,
  name VARCHAR(80) NOT NULL,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  color VARCHAR(20) NOT NULL DEFAULT 'slate',
  is_initial TINYINT(1) NOT NULL DEFAULT 0,
  is_terminal TINYINT(1) NOT NULL DEFAULT 0,
  outcome ENUM('open','won','lost') NOT NULL DEFAULT 'open',
  requires_remarks TINYINT(1) NOT NULL DEFAULT 0,
  requires_lender_confirmation TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stage_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_transitions (
  from_stage_id INT UNSIGNED NOT NULL,
  to_stage_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (from_stage_id, to_stage_id),
  CONSTRAINT fk_wt_from FOREIGN KEY (from_stage_id) REFERENCES workflow_stages(id) ON DELETE CASCADE,
  CONSTRAINT fk_wt_to FOREIGN KEY (to_stage_id) REFERENCES workflow_stages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_sources (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  code VARCHAR(40) NOT NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_source_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS loan_products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  code VARCHAR(40) NOT NULL,
  description VARCHAR(1000) NULL,
  min_amount DECIMAL(14,2) NULL,
  max_amount DECIMAL(14,2) NULL,
  interest_min DECIMAL(5,2) NULL COMMENT 'indicative only',
  interest_max DECIMAL(5,2) NULL COMMENT 'indicative only',
  tenure_min_months SMALLINT UNSIGNED NULL,
  tenure_max_months SMALLINT UNSIGNED NULL,
  max_vehicle_age_years TINYINT UNSIGNED NULL,
  min_monthly_income DECIMAL(12,2) NULL,
  eligible_employment VARCHAR(255) NULL COMMENT 'comma list of employment types',
  eligibility_notes VARCHAR(1000) NULL,
  processing_fee_type ENUM('none','fixed','percent') NOT NULL DEFAULT 'none',
  processing_fee_value DECIMAL(12,2) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_product_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS loan_product_documents (
  loan_product_id INT UNSIGNED NOT NULL,
  document_type_id INT UNSIGNED NOT NULL,
  is_mandatory TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (loan_product_id, document_type_id),
  CONSTRAINT fk_lpd_product FOREIGN KEY (loan_product_id) REFERENCES loan_products(id) ON DELETE CASCADE,
  CONSTRAINT fk_lpd_type FOREIGN KEY (document_type_id) REFERENCES document_types(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_partners (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL,
  name VARCHAR(150) NOT NULL,
  type ENUM('bank','nbfc') NOT NULL DEFAULT 'bank',
  logo_file_id BIGINT UNSIGNED NULL,
  website VARCHAR(190) NULL,
  head_office_address VARCHAR(500) NULL,
  rm_name VARCHAR(120) NULL,
  rm_mobile VARCHAR(15) NULL,
  rm_email VARCHAR(190) NULL,
  support_email VARCHAR(190) NULL,
  support_phone VARCHAR(20) NULL,
  empanelment_date DATE NULL,
  payout_terms VARCHAR(1000) NULL,
  notes VARCHAR(1000) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_bank_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_branches (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bank_partner_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  city VARCHAR(80) NULL,
  address VARCHAR(500) NULL,
  ifsc VARCHAR(11) NULL,
  contact_name VARCHAR(120) NULL,
  contact_phone VARCHAR(15) NULL,
  contact_email VARCHAR(190) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_bb_bank FOREIGN KEY (bank_partner_id) REFERENCES bank_partners(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bank_partner_id INT UNSIGNED NOT NULL,
  loan_product_id INT UNSIGNED NOT NULL,
  interest_min DECIMAL(5,2) NULL COMMENT 'indicative only',
  interest_max DECIMAL(5,2) NULL,
  max_ltv_percent DECIMAL(5,2) NULL,
  min_amount DECIMAL(14,2) NULL,
  max_amount DECIMAL(14,2) NULL,
  min_monthly_income DECIMAL(12,2) NULL,
  max_tenure_months SMALLINT UNSIGNED NULL,
  max_vehicle_age_years TINYINT UNSIGNED NULL,
  eligible_employment VARCHAR(255) NULL,
  processing_fee_text VARCHAR(255) NULL,
  eligibility_notes VARCHAR(1000) NULL,
  required_documents_notes VARCHAR(1000) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bank_product (bank_partner_id, loan_product_id),
  CONSTRAINT fk_bp_bank FOREIGN KEY (bank_partner_id) REFERENCES bank_partners(id) ON DELETE CASCADE,
  CONSTRAINT fk_bp_product FOREIGN KEY (loan_product_id) REFERENCES loan_products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS distributors (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  distributor_code VARCHAR(30) NOT NULL,
  name VARCHAR(150) NOT NULL,
  contact_person VARCHAR(120) NULL,
  mobile VARCHAR(15) NOT NULL,
  email VARCHAR(190) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  gstin VARCHAR(15) NULL,
  branch_id INT UNSIGNED NULL,
  parent_distributor_id INT UNSIGNED NULL,
  relationship_manager_id INT UNSIGNED NULL,
  status ENUM('pending','active','inactive') NOT NULL DEFAULT 'pending',
  notes VARCHAR(1000) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_distributor_code (distributor_code),
  CONSTRAINT fk_dist_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_dist_parent FOREIGN KEY (parent_distributor_id) REFERENCES distributors(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dsa_partners (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dsa_code VARCHAR(30) NOT NULL,
  partner_type ENUM('individual','business') NOT NULL DEFAULT 'individual',
  name VARCHAR(150) NOT NULL,
  business_name VARCHAR(190) NULL,
  contact_person VARCHAR(120) NULL,
  mobile VARCHAR(15) NOT NULL,
  alt_mobile VARCHAR(15) NULL,
  email VARCHAR(190) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  pan_enc VARCHAR(255) NULL,
  pan_last4 VARCHAR(4) NULL,
  gstin VARCHAR(15) NULL,
  bank_name VARCHAR(120) NULL,
  bank_account_enc VARCHAR(255) NULL,
  bank_account_last4 VARCHAR(4) NULL,
  bank_ifsc VARCHAR(11) NULL,
  branch_id INT UNSIGNED NULL,
  relationship_manager_id INT UNSIGNED NULL,
  distributor_id INT UNSIGNED NULL,
  agreement_file_id BIGINT UNSIGNED NULL,
  agreement_valid_till DATE NULL,
  verification_status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  status ENUM('pending','active','inactive','suspended') NOT NULL DEFAULT 'pending',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  rejection_reason VARCHAR(500) NULL,
  notes VARCHAR(1000) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_dsa_code (dsa_code),
  KEY idx_dsa_mobile (mobile),
  KEY idx_dsa_branch (branch_id),
  CONSTRAINT fk_dsa_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_dsa_rm FOREIGN KEY (relationship_manager_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_dsa_dist FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dealers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dealer_code VARCHAR(30) NOT NULL,
  showroom_name VARCHAR(190) NOT NULL,
  business_type ENUM('authorized_dealer','multi_brand','used_car','sub_dealer','other') NOT NULL DEFAULT 'authorized_dealer',
  vehicle_brands VARCHAR(255) NULL,
  contact_person VARCHAR(120) NOT NULL,
  mobile VARCHAR(15) NOT NULL,
  alt_mobile VARCHAR(15) NULL,
  email VARCHAR(190) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  gstin VARCHAR(15) NULL,
  pan_enc VARCHAR(255) NULL,
  pan_last4 VARCHAR(4) NULL,
  bank_name VARCHAR(120) NULL,
  bank_account_enc VARCHAR(255) NULL,
  bank_account_last4 VARCHAR(4) NULL,
  bank_ifsc VARCHAR(11) NULL,
  branch_id INT UNSIGNED NULL,
  relationship_manager_id INT UNSIGNED NULL,
  distributor_id INT UNSIGNED NULL,
  agreement_file_id BIGINT UNSIGNED NULL,
  agreement_valid_till DATE NULL,
  status ENUM('pending','active','inactive','rejected') NOT NULL DEFAULT 'pending',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  notes VARCHAR(1000) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_dealer_code (dealer_code),
  KEY idx_dealer_branch (branch_id),
  CONSTRAINT fk_dealer_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_dealer_rm FOREIGN KEY (relationship_manager_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_dealer_dist FOREIGN KEY (distributor_id) REFERENCES distributors(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS partner_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  partner_type ENUM('dsa','dealer','distributor') NOT NULL,
  partner_id INT UNSIGNED NOT NULL,
  document_type_id INT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  status ENUM('pending','verified','rejected','expired') NOT NULL DEFAULT 'pending',
  expiry_date DATE NULL,
  verified_by INT UNSIGNED NULL,
  verified_at DATETIME NULL,
  remarks VARCHAR(500) NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_pd_partner (partner_type, partner_id),
  CONSTRAINT fk_pd_type FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  CONSTRAINT fk_pd_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_code VARCHAR(30) NOT NULL,
  name VARCHAR(150) NOT NULL,
  mobile VARCHAR(15) NOT NULL,
  alt_mobile VARCHAR(15) NULL,
  email VARCHAR(190) NULL,
  dob DATE NULL,
  gender ENUM('male','female','other','undisclosed') NULL,
  pan_enc VARCHAR(255) NULL,
  pan_last4 VARCHAR(4) NULL,
  address VARCHAR(500) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  employment_type ENUM('salaried','self_employed_business','self_employed_professional','retired','other') NULL,
  employer_name VARCHAR(190) NULL,
  business_name VARCHAR(190) NULL,
  monthly_income DECIMAL(12,2) NULL,
  branch_id INT UNSIGNED NULL,
  relationship_manager_id INT UNSIGNED NULL,
  source_lead_id INT UNSIGNED NULL,
  notes TEXT NULL,
  retention_until DATE NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_customer_code (customer_code),
  KEY idx_customer_mobile (mobile),
  KEY idx_customer_branch (branch_id),
  KEY idx_customer_rm (relationship_manager_id),
  CONSTRAINT fk_customer_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_customer_rm FOREIGN KEY (relationship_manager_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vehicles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NULL,
  make VARCHAR(60) NOT NULL,
  model VARCHAR(80) NOT NULL,
  variant VARCHAR(80) NULL,
  manufacturing_year SMALLINT UNSIGNED NULL,
  registration_number VARCHAR(15) NULL,
  fuel_type ENUM('petrol','diesel','cng','electric','hybrid','other') NULL,
  vehicle_condition ENUM('new','used') NOT NULL DEFAULT 'new',
  vehicle_value DECIMAL(14,2) NULL,
  dealer_id INT UNSIGNED NULL,
  insurance_valid_till DATE NULL,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_vehicle_customer (customer_id),
  KEY idx_vehicle_reg (registration_number),
  CONSTRAINT fk_vehicle_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_vehicle_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_code VARCHAR(30) NOT NULL,
  customer_id INT UNSIGNED NULL,
  name VARCHAR(150) NOT NULL,
  mobile VARCHAR(15) NOT NULL,
  alt_mobile VARCHAR(15) NULL,
  email VARCHAR(190) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(10) NULL,
  address VARCHAR(500) NULL,
  employment_type ENUM('salaried','self_employed_business','self_employed_professional','retired','other') NULL,
  monthly_income DECIMAL(12,2) NULL,
  business_info VARCHAR(500) NULL,
  loan_amount DECIMAL(14,2) NULL,
  loan_product_id INT UNSIGNED NULL,
  vehicle_make VARCHAR(60) NULL,
  vehicle_model VARCHAR(80) NULL,
  vehicle_variant VARCHAR(80) NULL,
  vehicle_year SMALLINT UNSIGNED NULL,
  vehicle_reg_no VARCHAR(15) NULL,
  vehicle_value DECIMAL(14,2) NULL,
  down_payment DECIMAL(14,2) NULL,
  preferred_bank_id INT UNSIGNED NULL,
  lead_source_id INT UNSIGNED NULL,
  stage_id INT UNSIGNED NOT NULL,
  assigned_to INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  dealer_id INT UNSIGNED NULL,
  dsa_partner_id INT UNSIGNED NULL,
  referred_by_employee_id INT UNSIGNED NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  consent_given TINYINT(1) NOT NULL DEFAULT 0,
  next_follow_up_at DATETIME NULL,
  last_activity_at DATETIME NULL,
  notes TEXT NULL,
  lost_reason VARCHAR(500) NULL,
  utm_source VARCHAR(100) NULL,
  utm_medium VARCHAR(100) NULL,
  utm_campaign VARCHAR(150) NULL,
  utm_term VARCHAR(150) NULL,
  utm_content VARCHAR(150) NULL,
  source_page VARCHAR(255) NULL,
  external_ref VARCHAR(60) NULL,
  converted_at DATETIME NULL,
  archived_at DATETIME NULL,
  merged_into_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_lead_code (lead_code),
  KEY idx_lead_mobile (mobile),
  KEY idx_lead_stage (stage_id),
  KEY idx_lead_assigned (assigned_to, stage_id),
  KEY idx_lead_branch (branch_id, created_at),
  KEY idx_lead_created (created_at),
  KEY idx_lead_followup (next_follow_up_at),
  KEY idx_lead_dsa (dsa_partner_id),
  KEY idx_lead_dealer (dealer_id),
  CONSTRAINT fk_lead_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_product FOREIGN KEY (loan_product_id) REFERENCES loan_products(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_bank FOREIGN KEY (preferred_bank_id) REFERENCES bank_partners(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_source FOREIGN KEY (lead_source_id) REFERENCES lead_sources(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_stage FOREIGN KEY (stage_id) REFERENCES workflow_stages(id),
  CONSTRAINT fk_lead_assigned FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_dsa FOREIGN KEY (dsa_partner_id) REFERENCES dsa_partners(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_refemp FOREIGN KEY (referred_by_employee_id) REFERENCES employees(id) ON DELETE SET NULL,
  CONSTRAINT fk_lead_merged FOREIGN KEY (merged_into_id) REFERENCES leads(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_tags (
  lead_id INT UNSIGNED NOT NULL,
  tag VARCHAR(40) NOT NULL,
  PRIMARY KEY (lead_id, tag),
  KEY idx_tag (tag),
  CONSTRAINT fk_lt_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_assignments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_id INT UNSIGNED NOT NULL,
  from_user_id INT UNSIGNED NULL,
  to_user_id INT UNSIGNED NULL,
  assigned_by INT UNSIGNED NULL,
  method ENUM('manual','bulk','round_robin','branch','api','import','reassign') NOT NULL DEFAULT 'manual',
  remarks VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_la_lead (lead_id),
  CONSTRAINT fk_la_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_activities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  type ENUM('note','call','whatsapp','email','meeting','stage_change','assignment','import','merge','document','followup','system','conversion') NOT NULL,
  title VARCHAR(190) NOT NULL,
  body TEXT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_lact_lead (lead_id, created_at),
  CONSTRAINT fk_lact_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lead_status_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_id INT UNSIGNED NOT NULL,
  from_stage_id INT UNSIGNED NULL,
  to_stage_id INT UNSIGNED NOT NULL,
  changed_by INT UNSIGNED NULL,
  remarks VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL,
  KEY idx_lsh_lead (lead_id),
  KEY idx_lsh_created (created_at, to_stage_id),
  CONSTRAINT fk_lsh_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignment_state (
  scope_key VARCHAR(40) NOT NULL PRIMARY KEY,
  last_user_id INT UNSIGNED NULL,
  updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consent_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject_type ENUM('lead','customer') NOT NULL,
  subject_id INT UNSIGNED NOT NULL,
  purpose VARCHAR(190) NOT NULL,
  consent_text VARCHAR(1000) NULL,
  granted TINYINT(1) NOT NULL DEFAULT 1,
  channel ENUM('website','form','verbal','written','api','import','partner_portal') NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  recorded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  withdrawn_at DATETIME NULL,
  KEY idx_consent_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS loan_applications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  application_no VARCHAR(30) NOT NULL,
  lead_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NOT NULL,
  loan_product_id INT UNSIGNED NOT NULL,
  vehicle_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  stage_id INT UNSIGNED NOT NULL,
  sales_owner_id INT UNSIGNED NULL,
  processing_executive_id INT UNSIGNED NULL,
  dsa_partner_id INT UNSIGNED NULL,
  dealer_id INT UNSIGNED NULL,
  requested_amount DECIMAL(14,2) NOT NULL,
  requested_tenure_months SMALLINT UNSIGNED NULL,
  sanctioned_amount DECIMAL(14,2) NULL,
  disbursed_amount DECIMAL(14,2) NULL,
  interest_rate DECIMAL(5,2) NULL,
  tenure_months SMALLINT UNSIGNED NULL,
  emi DECIMAL(12,2) NULL,
  processing_fee DECIMAL(12,2) NULL,
  sanction_date DATE NULL,
  disbursement_date DATE NULL,
  final_bank_submission_id INT UNSIGNED NULL,
  rejection_reason VARCHAR(500) NULL,
  cancel_reason VARCHAR(500) NULL,
  remarks TEXT NULL,
  closed_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_application_no (application_no),
  KEY idx_app_stage (stage_id),
  KEY idx_app_branch (branch_id, created_at),
  KEY idx_app_customer (customer_id),
  KEY idx_app_owner (sales_owner_id),
  KEY idx_app_proc (processing_executive_id),
  KEY idx_app_disb (disbursement_date),
  KEY idx_app_dsa (dsa_partner_id),
  KEY idx_app_dealer (dealer_id),
  CONSTRAINT fk_app_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_customer FOREIGN KEY (customer_id) REFERENCES customers(id),
  CONSTRAINT fk_app_product FOREIGN KEY (loan_product_id) REFERENCES loan_products(id),
  CONSTRAINT fk_app_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_stage FOREIGN KEY (stage_id) REFERENCES workflow_stages(id),
  CONSTRAINT fk_app_owner FOREIGN KEY (sales_owner_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_proc FOREIGN KEY (processing_executive_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_dsa FOREIGN KEY (dsa_partner_id) REFERENCES dsa_partners(id) ON DELETE SET NULL,
  CONSTRAINT fk_app_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS loan_status_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  loan_application_id INT UNSIGNED NOT NULL,
  from_stage_id INT UNSIGNED NULL,
  to_stage_id INT UNSIGNED NOT NULL,
  changed_by INT UNSIGNED NULL,
  remarks VARCHAR(1000) NULL,
  rejection_reason VARCHAR(500) NULL,
  file_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_lsh_app (loan_application_id),
  KEY idx_lsh2_created (created_at, to_stage_id),
  CONSTRAINT fk_lsh_app FOREIGN KEY (loan_application_id) REFERENCES loan_applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_submissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  loan_application_id INT UNSIGNED NOT NULL,
  bank_partner_id INT UNSIGNED NOT NULL,
  bank_branch_id INT UNSIGNED NULL,
  bank_reference_no VARCHAR(60) NULL,
  status ENUM('submitted','under_review','additional_docs','sanctioned','rejected','withdrawn','disbursed') NOT NULL DEFAULT 'submitted',
  submitted_at DATETIME NOT NULL,
  submitted_by INT UNSIGNED NULL,
  sanctioned_amount DECIMAL(14,2) NULL,
  interest_rate DECIMAL(5,2) NULL,
  tenure_months SMALLINT UNSIGNED NULL,
  emi DECIMAL(12,2) NULL,
  processing_fee DECIMAL(12,2) NULL,
  sanction_date DATE NULL,
  sanction_letter_file_id BIGINT UNSIGNED NULL,
  lender_confirmation_ref VARCHAR(100) NULL,
  confirmed_by INT UNSIGNED NULL,
  confirmed_at DATETIME NULL,
  disbursed_amount DECIMAL(14,2) NULL,
  disbursement_date DATE NULL,
  disbursement_utr VARCHAR(60) NULL,
  disbursement_proof_file_id BIGINT UNSIGNED NULL,
  rejection_reason VARCHAR(500) NULL,
  remarks VARCHAR(1000) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_bs_app (loan_application_id),
  KEY idx_bs_bank (bank_partner_id, status),
  KEY idx_bs_disb (disbursement_date),
  CONSTRAINT fk_bs_app FOREIGN KEY (loan_application_id) REFERENCES loan_applications(id) ON DELETE CASCADE,
  CONSTRAINT fk_bs_bank FOREIGN KEY (bank_partner_id) REFERENCES bank_partners(id),
  CONSTRAINT fk_bs_bbranch FOREIGN KEY (bank_branch_id) REFERENCES bank_branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_submission_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bank_submission_id INT UNSIGNED NOT NULL,
  from_status VARCHAR(30) NULL,
  to_status VARCHAR(30) NOT NULL,
  changed_by INT UNSIGNED NULL,
  remarks VARCHAR(1000) NULL,
  file_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_bsh_bs (bank_submission_id),
  CONSTRAINT fk_bsh_bs FOREIGN KEY (bank_submission_id) REFERENCES bank_submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE loan_applications ADD CONSTRAINT fk_app_final_bs FOREIGN KEY (final_bank_submission_id) REFERENCES bank_submissions(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS loan_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NULL,
  lead_id INT UNSIGNED NULL,
  loan_application_id INT UNSIGNED NULL,
  document_type_id INT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  previous_id INT UNSIGNED NULL,
  status ENUM('pending','verified','rejected','expired','superseded') NOT NULL DEFAULT 'pending',
  expiry_date DATE NULL,
  verified_by INT UNSIGNED NULL,
  verified_at DATETIME NULL,
  remarks VARCHAR(500) NULL,
  uploaded_by INT UNSIGNED NULL,
  uploaded_via ENUM('staff','dsa','dealer','api') NOT NULL DEFAULT 'staff',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  KEY idx_ld_customer (customer_id, document_type_id),
  KEY idx_ld_app (loan_application_id),
  KEY idx_ld_lead (lead_id),
  KEY idx_ld_expiry (expiry_date),
  CONSTRAINT fk_ld_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
  CONSTRAINT fk_ld_lead FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL,
  CONSTRAINT fk_ld_app FOREIGN KEY (loan_application_id) REFERENCES loan_applications(id) ON DELETE SET NULL,
  CONSTRAINT fk_ld_type FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  CONSTRAINT fk_ld_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS follow_ups (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  related_type ENUM('lead','customer','loan_application','dsa','dealer') NOT NULL DEFAULT 'lead',
  related_id INT UNSIGNED NOT NULL,
  branch_id INT UNSIGNED NULL,
  type ENUM('call','meeting','whatsapp','email','visit') NOT NULL DEFAULT 'call',
  scheduled_at DATETIME NOT NULL,
  assigned_to INT UNSIGNED NOT NULL,
  priority ENUM('low','medium','high','urgent') NOT NULL DEFAULT 'medium',
  status ENUM('pending','completed','missed','rescheduled','cancelled') NOT NULL DEFAULT 'pending',
  outcome ENUM('connected','not_reachable','busy','switched_off','callback_requested','interested','not_interested','wrong_number','meeting_done','other') NULL,
  purpose VARCHAR(255) NULL,
  notes TEXT NULL,
  completed_at DATETIME NULL,
  rescheduled_from_id INT UNSIGNED NULL,
  reminded_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_fu_assigned (assigned_to, status, scheduled_at),
  KEY idx_fu_related (related_type, related_id),
  KEY idx_fu_sched (scheduled_at, status),
  CONSTRAINT fk_fu_user FOREIGN KEY (assigned_to) REFERENCES users(id),
  CONSTRAINT fk_fu_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS communication_templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  channel ENUM('whatsapp','sms','email') NOT NULL,
  purpose VARCHAR(60) NULL,
  subject VARCHAR(190) NULL,
  body TEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS communication_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  related_type VARCHAR(30) NOT NULL,
  related_id INT UNSIGNED NOT NULL,
  channel ENUM('call','whatsapp','sms','email') NOT NULL,
  to_value VARCHAR(190) NULL,
  template_id INT UNSIGNED NULL,
  subject VARCHAR(190) NULL,
  body TEXT NULL,
  status ENUM('opened','queued','sent','failed','logged') NOT NULL DEFAULT 'logged',
  user_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY idx_cl_related (related_type, related_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rto_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_no VARCHAR(30) NOT NULL,
  service_type ENUM('registration','ownership_transfer','hypothecation_addition','hypothecation_removal','noc','rc_duplicate','address_change','other') NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  vehicle_id INT UNSIGNED NULL,
  loan_application_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL,
  assigned_to INT UNSIGNED NULL,
  rto_office VARCHAR(120) NULL,
  status ENUM('new','documents_pending','in_progress','submitted_to_rto','completed','on_hold','cancelled') NOT NULL DEFAULT 'new',
  service_charge DECIMAL(12,2) NOT NULL DEFAULT 0,
  govt_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_received DECIMAL(12,2) NOT NULL DEFAULT 0,
  expected_completion_date DATE NULL,
  completed_at DATETIME NULL,
  external_reference VARCHAR(60) NULL COMMENT 'reference given by RTO/agent, entered manually',
  remarks TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_rto_no (request_no),
  KEY idx_rto_status (status),
  KEY idx_rto_branch (branch_id),
  CONSTRAINT fk_rto_customer FOREIGN KEY (customer_id) REFERENCES customers(id),
  CONSTRAINT fk_rto_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE SET NULL,
  CONSTRAINT fk_rto_app FOREIGN KEY (loan_application_id) REFERENCES loan_applications(id) ON DELETE SET NULL,
  CONSTRAINT fk_rto_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL,
  CONSTRAINT fk_rto_user FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rto_request_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rto_request_id INT UNSIGNED NOT NULL,
  from_status VARCHAR(30) NULL,
  to_status VARCHAR(30) NOT NULL,
  remarks VARCHAR(1000) NULL,
  changed_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_rh_rto FOREIGN KEY (rto_request_id) REFERENCES rto_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rto_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rto_request_id INT UNSIGNED NOT NULL,
  document_type_id INT UNSIGNED NOT NULL,
  file_id BIGINT UNSIGNED NOT NULL,
  is_completion_document TINYINT(1) NOT NULL DEFAULT 0,
  uploaded_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_rd_rto FOREIGN KEY (rto_request_id) REFERENCES rto_requests(id) ON DELETE CASCADE,
  CONSTRAINT fk_rd_type FOREIGN KEY (document_type_id) REFERENCES document_types(id),
  CONSTRAINT fk_rd_file FOREIGN KEY (file_id) REFERENCES files(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rto_service_checklists (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  service_type VARCHAR(40) NOT NULL,
  document_type_id INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_rto_check (service_type, document_type_id),
  CONSTRAINT fk_rsc_type FOREIGN KEY (document_type_id) REFERENCES document_types(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users ADD CONSTRAINT fk_user_dsa FOREIGN KEY (dsa_partner_id) REFERENCES dsa_partners(id) ON DELETE SET NULL;
ALTER TABLE users ADD CONSTRAINT fk_user_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL;
ALTER TABLE targets ADD CONSTRAINT fk_target_dsa FOREIGN KEY (dsa_partner_id) REFERENCES dsa_partners(id) ON DELETE CASCADE;
ALTER TABLE targets ADD CONSTRAINT fk_target_dealer FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE CASCADE;

SET FOREIGN_KEY_CHECKS = 1;
INSERT IGNORE INTO migrations (migration, batch, ran_at) VALUES ('003_crm.sql', 1, NOW());

-- ===== 004_finance_ops.sql =====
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
INSERT IGNORE INTO migrations (migration, batch, ran_at) VALUES ('004_finance_ops.sql', 1, NOW());
