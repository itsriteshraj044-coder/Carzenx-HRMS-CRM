<?php
declare(strict_types=1);

/**
 * Essential configuration records for a fresh installation.
 * Inserts only configuration (roles, permissions, workflow stages, master lists, templates).
 * It never inserts customers, employees, leads, or financial transactions.
 * Rates, quotas and statutory values are intentionally left blank for HR / Accounts to configure.
 * Idempotent: safe to run more than once.
 */

use App\Core\DB;
use App\Services\PermissionCatalog;

final class DefaultSeeder
{
    public static function run(array $company = []): void
    {
        self::rbac();
        self::settings($company);
        self::workflow();
        self::masters();
        self::templates();
    }

    public static function rbac(): void
    {
        PermissionCatalog::sync();
        foreach (PermissionCatalog::ROLES as $slug => [$name, $scope, $portal, $desc]) {
            DB::query('INSERT INTO roles (name, slug, description, data_scope, portal, is_system) VALUES (?, ?, ?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE is_system = 1', [$name, $slug, $desc, $scope, $portal]);
        }
        $permIds = DB::pairs('SELECT `key`, id FROM permissions');
        foreach (PermissionCatalog::defaults() as $slug => $modules) {
            $roleId = (int) DB::value('SELECT id FROM roles WHERE slug = ?', [$slug]);
            if (!$roleId || (int) DB::value('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$roleId]) > 0) continue; // keep admin customisations
            foreach ($modules as $module => $actions) {
                $list = $actions === ['*'] ? array_keys(PermissionCatalog::MODULES[$module] ?? []) : $actions;
                foreach ($list as $a) {
                    $pid = $permIds["{$module}.{$a}"] ?? null;
                    if ($pid) DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [$roleId, $pid]);
                }
            }
        }
    }

    public static function settings(array $c): void
    {
        $defaults = [
            ['company.name', $c['company_name'] ?? 'Carzenx Pvt. Ltd.', 'company'],
            ['company.app_name', 'Carzenx Business Suite', 'company'],
            ['company.website', 'https://carzenx.in/', 'company'],
            ['company.email', $c['company_email'] ?? '', 'company'],
            ['company.phone', '', 'company'],
            ['company.address', '', 'company'],
            ['company.gstin', '', 'company'],
            ['company.cin', '', 'company'],
            ['company.currency', $c['currency'] ?? 'INR', 'company'],
            ['company.timezone', $c['timezone'] ?? 'Asia/Kolkata', 'company'],
            ['company.date_format', 'd M Y', 'company'],
            ['company.fy_start_month', '4', 'company'],
            ['security.max_failed_logins', '5', 'security'],
            ['security.lockout_minutes', '30', 'security'],
            ['security.password_min_length', '10', 'security'],
            ['security.require_email_otp', '0', 'security'],
            ['leads.duplicate_window_days', '90', 'crm'],
            ['leads.auto_assign', 'round_robin', 'crm'],
            ['leads.overdue_followup_hours', '0', 'crm'],
            ['attendance.gps_enabled', '0', 'attendance'],
            ['payroll.lop_basis', 'calendar_days', 'payroll'],
            ['payroll.include_reimbursements', '1', 'payroll'],
            ['retention.customer_years', '', 'retention'],
            ['retention.audit_log_days', '', 'retention'],
            ['retention.api_log_days', '90', 'retention'],
            ['backup.retention_count', '10', 'backup'],
            ['backup.auto_enabled', '0', 'backup'],
            ['backup.auto_frequency', 'daily', 'backup'],
        ];
        foreach ($defaults as [$k, $v, $g]) {
            DB::query('INSERT IGNORE INTO system_settings (`key`, value, `group`, updated_at) VALUES (?, ?, ?, NOW())', [$k, $v, $g]);
        }
        foreach (App\Core\Numbering::DEFAULTS as $type => $fmt) {
            DB::query('INSERT IGNORE INTO system_settings (`key`, value, `group`, updated_at) VALUES (?, ?, ?, NOW())', ['numbering.' . $type, $fmt, 'numbering']);
        }
    }

    public static function workflow(): void
    {
        $lead = [
            ['new_lead', 'New Lead', 'slate', 1, 0, 'open', 0, 0],
            ['assigned', 'Assigned', 'blue', 0, 0, 'open', 0, 0],
            ['contacted', 'Contacted', 'indigo', 0, 0, 'open', 0, 0],
            ['interested', 'Interested', 'violet', 0, 0, 'open', 0, 0],
            ['eligibility_review', 'Eligibility Review', 'amber', 0, 0, 'open', 0, 0],
            ['converted', 'Converted to Application', 'green', 0, 1, 'won', 0, 0],
            ['lead_rejected', 'Rejected', 'red', 0, 1, 'lost', 1, 0],
            ['lead_cancelled', 'Cancelled', 'gray', 0, 1, 'lost', 1, 0],
        ];
        $app = [
            ['documents_pending', 'Documents Pending', 'amber', 1, 0, 'open', 0, 0],
            ['documents_received', 'Documents Received', 'blue', 0, 0, 'open', 0, 0],
            ['document_verification', 'Document Verification', 'indigo', 0, 0, 'open', 0, 0],
            ['application_created', 'Application Created', 'violet', 0, 0, 'open', 0, 0],
            ['submitted_to_bank', 'Submitted to Bank', 'sky', 0, 0, 'open', 0, 0],
            ['under_bank_review', 'Under Bank Review', 'sky', 0, 0, 'open', 0, 0],
            ['additional_docs_required', 'Additional Documents Required', 'orange', 0, 0, 'open', 1, 0],
            ['sanctioned', 'Sanctioned', 'teal', 0, 0, 'open', 0, 1],
            ['agreement_pending', 'Agreement Pending', 'cyan', 0, 0, 'open', 0, 0],
            ['disbursement_pending', 'Disbursement Pending', 'lime', 0, 0, 'open', 0, 0],
            ['disbursed', 'Disbursed', 'green', 0, 0, 'open', 0, 1],
            ['commission_pending', 'Commission Pending', 'emerald', 0, 0, 'open', 0, 0],
            ['commission_received', 'Commission Received', 'emerald', 0, 0, 'open', 0, 0],
            ['closed', 'Closed', 'green', 0, 1, 'won', 0, 0],
            ['rejected', 'Rejected', 'red', 0, 1, 'lost', 1, 0],
            ['cancelled', 'Cancelled', 'gray', 0, 1, 'lost', 1, 0],
        ];
        $order = 0;
        foreach (['lead' => $lead, 'application' => $app] as $entity => $stages) {
            foreach ($stages as [$code, $name, $color, $initial, $terminal, $outcome, $remarks, $lender]) {
                $order += 10;
                DB::query('INSERT IGNORE INTO workflow_stages (entity, code, name, sort_order, color, is_initial, is_terminal, outcome, requires_remarks, requires_lender_confirmation)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$entity, $code, $name, $order, $color, $initial, $terminal, $outcome, $remarks, $lender]);
            }
        }
        if ((int) DB::value('SELECT COUNT(*) FROM workflow_transitions') > 0) return;
        $id = DB::pairs('SELECT code, id FROM workflow_stages');
        $t = static function (string $from, array $tos) use ($id): void {
            foreach ($tos as $to) if (isset($id[$from], $id[$to])) DB::query('INSERT IGNORE INTO workflow_transitions VALUES (?, ?)', [$id[$from], $id[$to]]);
        };
        $leadOpen = ['new_lead', 'assigned', 'contacted', 'interested', 'eligibility_review'];
        $t('new_lead', ['assigned', 'contacted']);
        $t('assigned', ['contacted']);
        $t('contacted', ['interested', 'eligibility_review']);
        $t('interested', ['eligibility_review', 'contacted']);
        $t('eligibility_review', ['interested']);
        foreach ($leadOpen as $s) $t($s, ['lead_rejected', 'lead_cancelled']);
        $t('lead_rejected', ['contacted']);
        $t('lead_cancelled', ['contacted']);

        $seq = ['documents_pending', 'documents_received', 'document_verification', 'application_created', 'submitted_to_bank',
            'under_bank_review', 'sanctioned', 'agreement_pending', 'disbursement_pending', 'disbursed', 'commission_pending', 'commission_received', 'closed'];
        for ($i = 0; $i < count($seq) - 1; $i++) $t($seq[$i], [$seq[$i + 1]]);
        foreach (array_slice($seq, 0, 9) as $s) $t($s, ['rejected', 'cancelled']);
        $t('documents_received', ['documents_pending']);
        $t('document_verification', ['documents_pending']);
        $t('under_bank_review', ['additional_docs_required']);
        $t('submitted_to_bank', ['additional_docs_required']);
        $t('additional_docs_required', ['under_bank_review', 'submitted_to_bank', 'rejected', 'cancelled']);
        $t('sanctioned', ['disbursement_pending']);
        $t('disbursed', ['closed']);
        $t('commission_pending', ['closed']);
        $t('rejected', ['documents_pending']);
    }

    public static function masters(): void
    {
        $sources = [['Company Website', 'website'], ['Facebook Ads', 'facebook_ads'], ['Instagram Ads', 'instagram_ads'], ['Google Ads', 'google_ads'],
            ['WhatsApp', 'whatsapp'], ['Walk-in', 'walk_in'], ['Dealer Referral', 'dealer_referral'], ['DSA Referral', 'dsa_referral'],
            ['Employee Referral', 'employee_referral'], ['Telecalling', 'telecalling'], ['Direct Customer', 'direct'], ['Manual Entry', 'manual'], ['Bulk Import', 'import']];
        foreach ($sources as [$n, $c]) DB::query('INSERT IGNORE INTO lead_sources (name, code, is_system) VALUES (?, ?, 1)', [$n, $c]);

        $products = [['New Car Loan', 'new_car_loan'], ['Used Car Loan', 'used_car_loan'], ['Car Loan Balance Transfer', 'car_loan_bt'],
            ['Car Loan Top-Up', 'car_loan_topup'], ['Car Refinance', 'car_refinance'], ['Loan Against Car', 'loan_against_car']];
        foreach ($products as [$n, $c]) DB::query('INSERT IGNORE INTO loan_products (name, code, description) VALUES (?, ?, ?)', [$n, $c, 'Configure amount, tenure, eligibility and fee rules before use. Rates shown to customers are indicative only.']);

        $docs = [
            ['PAN Card', 'pan', 'kyc', 'any', 1, 0], ['Identity Proof (authorised)', 'identity_proof', 'kyc', 'any', 1, 0],
            ['Address Proof', 'address_proof', 'kyc', 'any', 1, 0], ['Photograph', 'photo', 'kyc', 'any', 0, 0],
            ['Bank Statement', 'bank_statement', 'income', 'customer', 1, 0], ['Salary Slip', 'salary_slip', 'income', 'customer', 1, 0],
            ['Income Tax Return', 'itr', 'income', 'customer', 1, 0], ['Employment Proof', 'employment_proof', 'income', 'customer', 0, 0],
            ['Business Proof', 'business_proof', 'income', 'customer', 0, 0], ['Vehicle RC', 'vehicle_rc', 'vehicle', 'customer', 0, 0],
            ['Vehicle Insurance', 'vehicle_insurance', 'vehicle', 'customer', 0, 1], ['Vehicle Quotation', 'vehicle_quotation', 'vehicle', 'customer', 0, 1],
            ['Loan Application Form', 'loan_form', 'loan', 'customer', 0, 0], ['Sanction Letter', 'sanction_letter', 'loan', 'customer', 0, 1],
            ['Disbursement Proof', 'disbursement_proof', 'loan', 'customer', 0, 0], ['NOC', 'noc', 'vehicle', 'customer', 0, 0],
            ['Appointment Letter', 'appointment_letter', 'employee', 'employee', 0, 0], ['Employee Agreement', 'employee_agreement', 'employee', 'employee', 0, 0],
            ['Educational Certificate', 'education_certificate', 'employee', 'employee', 0, 0], ['Experience / Relieving Letter', 'experience_letter', 'employee', 'employee', 0, 0],
            ['Cancelled Cheque', 'cancelled_cheque', 'kyc', 'any', 1, 0], ['GST Certificate', 'gst_certificate', 'partner', 'partner', 0, 0],
            ['Partner Agreement', 'partner_agreement', 'partner', 'partner', 0, 1], ['Form 29 / 30 (Transfer)', 'rto_form_29_30', 'vehicle', 'customer', 0, 0],
            ['Form 34 / 35 (Hypothecation)', 'rto_form_34_35', 'vehicle', 'customer', 0, 0], ['Other Document', 'other', 'other', 'any', 0, 0],
        ];
        $i = 0;
        foreach ($docs as [$n, $c, $cat, $applies, $sens, $exp]) {
            DB::query('INSERT IGNORE INTO document_types (name, code, category, applies_to, is_sensitive, has_expiry, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)', [$n, $c, $cat, $applies, $sens, $exp, $i += 10]);
        }

        // Leave types: quotas are 0 until HR configures them per company policy.
        $leaves = [['Casual Leave', 'CL', 1], ['Sick Leave', 'SL', 1], ['Earned Leave', 'EL', 1], ['Paid Leave', 'PL', 1], ['Unpaid Leave', 'LWP', 0],
            ['Compensatory Off', 'COMP', 1], ['Maternity Leave', 'ML', 1], ['Paternity Leave', 'PTL', 1]];
        foreach ($leaves as [$n, $c, $paid]) {
            DB::query('INSERT IGNORE INTO leave_types (name, code, is_paid, annual_quota, accrual, allow_negative, gender_restriction) VALUES (?, ?, ?, 0, ?, ?, ?)',
                [$n, $c, $paid, $c === 'LWP' || $c === 'COMP' ? 'none' : 'annual', $c === 'LWP' ? 1 : 0, $c === 'ML' ? 'female' : ($c === 'PTL' ? 'male' : 'any')]);
        }

        if (!(int) DB::value('SELECT COUNT(*) FROM shifts')) {
            DB::insert('shifts', ['name' => 'General Shift', 'code' => 'GEN', 'type' => 'general', 'start_time' => '09:30:00', 'end_time' => '18:30:00',
                'grace_minutes' => 0, 'break_minutes' => 60, 'full_day_minutes' => 480, 'half_day_minutes' => 240, 'weekly_offs' => '0', 'is_default' => 1]);
        }
        if (!(int) DB::value('SELECT COUNT(*) FROM attendance_policies')) {
            DB::insert('attendance_policies', ['name' => 'Default Policy', 'allow_wfh' => 0, 'allow_field' => 1, 'require_gps' => 0, 'geofence_enabled' => 0, 'is_default' => 1, 'allow_self_checkin' => 1]);
        }

        foreach ([['Travel', 'travel'], ['Fuel', 'fuel'], ['Office', 'office'], ['Marketing', 'marketing'], ['Branch', 'branch'], ['Client Meeting', 'client_meeting'], ['Other', 'other']] as [$n, $c]) {
            DB::query('INSERT IGNORE INTO expense_categories (name, code) VALUES (?, ?)', [$n, $c]);
        }

        $kpis = [['Leads Created', 'leads_created', 'leads_created', 'count'], ['Leads Converted', 'leads_converted', 'leads_converted', 'count'],
            ['Applications Submitted', 'applications_submitted', 'applications_submitted', 'count'], ['Loans Disbursed (count)', 'disbursement_count', 'disbursement_count', 'count'],
            ['Disbursement Amount', 'disbursement_amount', 'disbursement_amount', 'amount'], ['Follow-ups Completed', 'followups_completed', 'followups_completed', 'count']];
        foreach ($kpis as [$n, $c, $m, $u]) DB::query('INSERT IGNORE INTO kpis (name, code, metric, unit) VALUES (?, ?, ?, ?)', [$n, $c, $m, $u]);

        if (!(int) DB::value('SELECT COUNT(*) FROM onboarding_items')) {
            $items = [['Collect signed offer / appointment letter', 'documents'], ['Collect identity, address and PAN documents', 'documents'],
                ['Collect bank details and cancelled cheque', 'finance'], ['Create system login and assign role', 'it'], ['Assign branch, shift and reporting manager', 'hr'],
                ['Configure salary structure', 'finance'], ['Induction and policy walkthrough', 'training']];
            $o = 0;
            foreach ($items as [$t, $cat]) DB::insert('onboarding_items', ['title' => $t, 'category' => $cat, 'sort_order' => $o += 10]);
        }
    }

    public static function templates(): void
    {
        if (!(int) DB::value('SELECT COUNT(*) FROM letter_templates')) {
            $sig = '<p style="margin-top:40px">For {{company_name}}<br><br><br>Authorised Signatory</p>';
            $t = [
                ['offer', 'Offer Letter', '<p>Date: {{date}}</p><p>Dear {{candidate_name}},</p><p>We are pleased to offer you the position of <strong>{{designation}}</strong> at {{company_name}}, based at our {{branch}} office.</p><p>Your annual cost to company will be <strong>{{ctc}}</strong>. Your expected date of joining is {{joining_date}}.</p><p>This offer is subject to verification of your documents and acceptance of company policies. Please sign and return a copy of this letter as acceptance.</p>' . $sig],
                ['appointment', 'Appointment Letter', '<p>Date: {{date}}</p><p>Dear {{employee_name}} ({{employee_code}}),</p><p>Further to your acceptance of our offer, you are appointed as <strong>{{designation}}</strong> in the {{department}} department at {{company_name}}, effective {{joining_date}}.</p><p>You will report to {{manager_name}} at our {{branch}} office. Your probation period is {{probation_months}} months.</p><p>Your employment is governed by the company\'s policies as amended from time to time.</p>' . $sig],
                ['experience', 'Experience Letter', '<p>Date: {{date}}</p><p><strong>TO WHOM IT MAY CONCERN</strong></p><p>This is to certify that {{employee_name}} (Employee ID {{employee_code}}) was employed with {{company_name}} from {{joining_date}} to {{exit_date}}, and last held the position of {{designation}}.</p><p>We wish them success in their future endeavours.</p>' . $sig],
                ['relieving', 'Relieving Letter', '<p>Date: {{date}}</p><p>Dear {{employee_name}},</p><p>This is to confirm that you have been relieved from the services of {{company_name}} with effect from the close of business on {{exit_date}}, subject to completion of exit formalities.</p><p>Your employment period was {{joining_date}} to {{exit_date}}, last designation {{designation}}.</p>' . $sig],
                ['salary_certificate', 'Salary Certificate', '<p>Date: {{date}}</p><p><strong>TO WHOM IT MAY CONCERN</strong></p><p>This is to certify that {{employee_name}} (Employee ID {{employee_code}}) is employed with {{company_name}} as {{designation}} since {{joining_date}}.</p><p>Their current monthly gross salary is {{monthly_gross}} and annual CTC is {{ctc}}.</p><p>This certificate is issued on the request of the employee.</p>' . $sig],
            ];
            foreach ($t as [$type, $name, $body]) DB::insert('letter_templates', ['type' => $type, 'name' => $name, 'body' => $body]);
        }
        if (!(int) DB::value('SELECT COUNT(*) FROM communication_templates')) {
            $c = [
                ['Intro message', 'whatsapp', 'intro', null, 'Hello {{name}}, this is {{agent}} from {{company}}. Thank you for your interest in a {{product}}. When is a good time to discuss your requirement?'],
                ['Document request', 'whatsapp', 'documents', null, 'Hello {{name}}, to proceed with your {{product}} application please share: {{documents}}. Reply here if you have any questions. - {{agent}}, {{company}}'],
                ['Follow-up reminder', 'whatsapp', 'followup', null, 'Hello {{name}}, following up on your {{product}} enquiry. Please let us know a convenient time to talk. - {{agent}}, {{company}}'],
                ['Application update', 'email', 'status', 'Update on your application {{application_no}}', "Dear {{name}},\n\nYour application {{application_no}} is now at the stage: {{stage}}.\n\nFor any questions, reply to this email or call your relationship manager {{agent}}.\n\nRegards,\n{{company}}"],
            ];
            foreach ($c as [$n, $ch, $p, $s, $b]) DB::insert('communication_templates', ['name' => $n, 'channel' => $ch, 'purpose' => $p, 'subject' => $s, 'body' => $b]);
        }
    }
}
