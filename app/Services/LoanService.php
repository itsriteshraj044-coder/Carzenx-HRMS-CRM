<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Money as M;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\ValidationException;

final class LoanService
{
    public const SCOPE = ['branch' => 'branch_id', 'owners' => ['sales_owner_id', 'processing_executive_id', 'created_by'], 'dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id'];
    public const SUB_STATUSES = ['submitted' => 'Submitted', 'under_review' => 'Under review', 'additional_docs' => 'Additional documents required', 'sanctioned' => 'Sanctioned', 'rejected' => 'Rejected by lender', 'withdrawn' => 'Withdrawn', 'disbursed' => 'Disbursed'];
    private const SUB_FLOW = ['submitted' => ['under_review', 'additional_docs', 'sanctioned', 'rejected', 'withdrawn'], 'under_review' => ['additional_docs', 'sanctioned', 'rejected', 'withdrawn'],
        'additional_docs' => ['under_review', 'sanctioned', 'rejected', 'withdrawn'], 'sanctioned' => ['disbursed', 'withdrawn'], 'rejected' => [], 'withdrawn' => [], 'disbursed' => []];

    public static function emi(string $principal, ?string $ratePa, ?int $months): ?string
    {
        if (!$ratePa || !$months || M::cmp($principal, 0) <= 0) return null;
        $r = (float) $ratePa / 1200;
        $p = (float) $principal;
        if ($r == 0.0) return M::div($principal, (string) $months);
        $f = (1 + $r) ** $months;
        return M::round(sprintf('%.6F', $p * $r * $f / ($f - 1)));
    }

    /** Finds a customer by mobile in the user's scope or creates one. */
    public static function customerFromLead(array $lead): int
    {
        if ($lead['customer_id']) return (int) $lead['customer_id'];
        $existing = DB::value('SELECT id FROM customers WHERE mobile = ? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$lead['mobile']]);
        if ($existing) { DB::update('leads', ['customer_id' => $existing], 'id = ?', [$lead['id']]); return (int) $existing; }
        $cid = DB::insert('customers', [
            'customer_code' => Numbering::next('customer'), 'name' => $lead['name'], 'mobile' => $lead['mobile'], 'alt_mobile' => $lead['alt_mobile'], 'email' => $lead['email'],
            'address' => $lead['address'], 'city' => $lead['city'], 'state' => $lead['state'], 'pincode' => $lead['pincode'], 'employment_type' => $lead['employment_type'],
            'monthly_income' => $lead['monthly_income'], 'business_name' => $lead['business_info'], 'branch_id' => $lead['branch_id'], 'relationship_manager_id' => $lead['assigned_to'] ?: Auth::id(),
            'source_lead_id' => $lead['id'], 'created_by' => Auth::id(),
        ]);
        DB::update('leads', ['customer_id' => $cid], 'id = ?', [$lead['id']]);
        DB::query("INSERT INTO consent_records (subject_type, subject_id, purpose, consent_text, granted, channel, ip, recorded_by, created_at)
                   SELECT 'customer', ?, purpose, consent_text, granted, channel, ip, recorded_by, NOW() FROM consent_records WHERE subject_type = 'lead' AND subject_id = ? AND withdrawn_at IS NULL", [$cid, $lead['id']]);
        Audit::log('create', 'customers', $cid, null, ['from_lead' => $lead['lead_code']]);
        return $cid;
    }

    public static function create(array $d, ?array $lead = null): int
    {
        return DB::transaction(function () use ($d, $lead) {
            $stage = LeadService::initialStage('application');
            if ($lead) {
                // Lock the lead: two conversions at the same moment must not create two applications.
                $lead = DB::one('SELECT * FROM leads WHERE id = ? FOR UPDATE', [$lead['id']]) ?? throw new \App\Core\HttpException(404);
                if ($lead['converted_at']) throw ValidationException::one('_', 'This lead is already converted.');
                $d['customer_id'] = self::customerFromLead($lead);
                $d['lead_id'] = $lead['id'];
                $d['dsa_partner_id'] ??= $lead['dsa_partner_id'];
                $d['dealer_id'] ??= $lead['dealer_id'];
                $d['branch_id'] ??= $lead['branch_id'];
                $d['sales_owner_id'] ??= $lead['assigned_to'];
                if (!empty($lead['vehicle_make']) && !empty($lead['vehicle_model']) && empty($d['vehicle_id'])) {
                    $d['vehicle_id'] = DB::insert('vehicles', ['customer_id' => $d['customer_id'], 'make' => $lead['vehicle_make'], 'model' => $lead['vehicle_model'], 'variant' => $lead['vehicle_variant'],
                        'manufacturing_year' => $lead['vehicle_year'], 'registration_number' => $lead['vehicle_reg_no'], 'vehicle_value' => $lead['vehicle_value'],
                        'vehicle_condition' => $lead['vehicle_reg_no'] ? 'used' : 'new', 'dealer_id' => $lead['dealer_id'], 'created_by' => Auth::id()]);
                }
            }
            $d['application_no'] = Numbering::next('loan_application');
            $d['stage_id'] = $stage['id'];
            $d['created_by'] = Auth::id();
            $d['sales_owner_id'] ??= Auth::id();
            $id = DB::insert('loan_applications', $d);
            DB::insert('loan_status_history', ['loan_application_id' => $id, 'from_stage_id' => null, 'to_stage_id' => $stage['id'], 'changed_by' => Auth::id(), 'remarks' => $lead ? 'Created from lead ' . $lead['lead_code'] : 'Application created', 'created_at' => date('Y-m-d H:i:s')]);
            DB::query("UPDATE loan_documents SET loan_application_id = ?, customer_id = ? WHERE lead_id = ? AND loan_application_id IS NULL", [$id, $d['customer_id'], $lead['id'] ?? 0]);
            if ($lead) {
                $conv = LeadService::stage('converted');
                DB::update('leads', ['stage_id' => $conv['id'], 'converted_at' => date('Y-m-d H:i:s')], 'id = ?', [$lead['id']]);
                DB::insert('lead_status_history', ['lead_id' => $lead['id'], 'from_stage_id' => $lead['stage_id'], 'to_stage_id' => $conv['id'], 'changed_by' => Auth::id(), 'remarks' => 'Converted to application ' . $d['application_no'], 'created_at' => date('Y-m-d H:i:s')]);
                LeadService::activity((int) $lead['id'], 'conversion', 'Converted to loan application ' . $d['application_no']);
            }
            if (!empty($d['processing_executive_id']) && (int) $d['processing_executive_id'] !== Auth::id()) Notifier::send((int) $d['processing_executive_id'], 'loan_status', 'Application assigned: ' . $d['application_no'], 'You are the processing executive.', '/loans/' . $id);
            Audit::log('create', 'loans', $id, null, $d);
            return $id;
        });
    }

    public static function changeStage(array $app, int $toId, ?string $remarks, ?int $fileId = null, bool $system = false): array
    {
        $to = DB::one("SELECT * FROM workflow_stages WHERE id = ? AND entity = 'application' AND is_active = 1", [$toId]) ?? throw ValidationException::one('stage_id', 'Invalid stage.');
        if ((int) $app['stage_id'] === $toId) throw ValidationException::one('stage_id', 'Already at this stage.');
        if (!$system && !DB::value('SELECT COUNT(*) FROM workflow_transitions WHERE from_stage_id = ? AND to_stage_id = ?', [$app['stage_id'], $toId])) throw ValidationException::one('stage_id', 'This stage change is not allowed by the configured workflow.');
        if (!$system && (int) $to['requires_lender_confirmation']) {
            $need = $to['code'] === 'disbursed' ? 'disbursed' : 'sanctioned';
            $ok = DB::value('SELECT COUNT(*) FROM bank_submissions WHERE loan_application_id = ? AND status ' . ($need === 'sanctioned' ? "IN ('sanctioned','disbursed')" : "= 'disbursed'") . ' AND lender_confirmation_ref IS NOT NULL', [$app['id']]);
            if (!$ok) throw ValidationException::one('stage_id', 'Record the lender\'s ' . $need . ' confirmation on a bank submission first. The application moves to “' . $to['name'] . '” automatically.');
        }
        if ((int) $to['requires_remarks'] && !$remarks) throw ValidationException::one('remarks', 'Remarks are required for “' . $to['name'] . '”.');
        DB::transaction(function () use ($app, $to, $remarks, $fileId) {
            $upd = ['stage_id' => $to['id']];
            if ($to['code'] === 'rejected') $upd['rejection_reason'] = $remarks;
            if ($to['code'] === 'cancelled') $upd['cancel_reason'] = $remarks;
            if ($to['is_terminal']) $upd['closed_at'] = date('Y-m-d H:i:s');
            DB::update('loan_applications', $upd, 'id = ?', [$app['id']]);
            DB::insert('loan_status_history', ['loan_application_id' => $app['id'], 'from_stage_id' => $app['stage_id'], 'to_stage_id' => $to['id'], 'changed_by' => Auth::id(), 'remarks' => $remarks,
                'rejection_reason' => $to['code'] === 'rejected' ? $remarks : null, 'file_id' => $fileId, 'created_at' => date('Y-m-d H:i:s')]);
            Audit::log('stage', 'loans', (int) $app['id'], ['stage_id' => $app['stage_id']], ['stage_id' => $to['id'], 'remarks' => $remarks]);
            $notify = array_filter(array_unique([(int) $app['sales_owner_id'], (int) $app['processing_executive_id']]), fn($u) => $u && $u !== Auth::id());
            if ($notify) Notifier::send($notify, 'loan_status', $app['application_no'] . ' → ' . $to['name'], $remarks ?? '', '/loans/' . $app['id']);
            foreach (['dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id'] as $col) {
                if ($app[$col]) { $pu = DB::column('SELECT id FROM users WHERE ' . $col . ' = ? AND status = \'active\'', [$app[$col]]); if ($pu) Notifier::send($pu, 'loan_status', 'Application ' . $app['application_no'] . ': ' . $to['name'], '', '/partner/applications/' . $app['id']); }
            }
        });
        return $to;
    }

    /** Moves the application to $code if not already past it (used after lender confirmations). */
    public static function advanceTo(int $appId, string $code, string $remarks): void
    {
        $app = DB::find('loan_applications', $appId);
        $target = DB::one('SELECT * FROM workflow_stages WHERE code = ?', [$code]);
        $cur = DB::find('workflow_stages', (int) $app['stage_id']);
        if (!$target || (int) $cur['sort_order'] >= (int) $target['sort_order'] || $cur['is_terminal']) return;
        self::changeStage($app, (int) $target['id'], $remarks, null, true);
    }

    public static function addSubmission(array $app, array $d): int
    {
        if (DB::value("SELECT COUNT(*) FROM bank_submissions WHERE loan_application_id = ? AND bank_partner_id = ? AND status NOT IN ('rejected','withdrawn')", [$app['id'], $d['bank_partner_id']])) {
            throw ValidationException::one('bank_partner_id', 'There is already an active submission to this lender.');
        }
        return DB::transaction(function () use ($app, $d) {
            $id = DB::insert('bank_submissions', $d + ['loan_application_id' => $app['id'], 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'submitted_by' => Auth::id()]);
            DB::insert('bank_submission_history', ['bank_submission_id' => $id, 'from_status' => null, 'to_status' => 'submitted', 'changed_by' => Auth::id(), 'remarks' => $d['remarks'] ?? null, 'created_at' => date('Y-m-d H:i:s')]);
            self::advanceTo((int) $app['id'], 'submitted_to_bank', 'Submitted to ' . DB::value('SELECT name FROM bank_partners WHERE id = ?', [$d['bank_partner_id']]));
            Audit::log('submit', 'bank_submissions', $id, null, $d);
            return $id;
        });
    }

    /** Records a lender decision on a submission. Sanction / disbursal require loans.approve + confirmation reference. */
    public static function updateSubmission(array $bs, string $status, array $d, ?int $fileId): void
    {
        if (!in_array($status, self::SUB_FLOW[$bs['status']] ?? [], true)) throw ValidationException::one('status', 'Cannot change from ' . self::SUB_STATUSES[$bs['status']] . ' to ' . (self::SUB_STATUSES[$status] ?? $status) . '.');
        $upd = ['status' => $status, 'remarks' => $d['remarks'] ?? $bs['remarks']];
        if (in_array($status, ['sanctioned', 'disbursed'], true)) {
            Auth::authorize('loans.approve');
            if (empty($d['lender_confirmation_ref'])) throw ValidationException::one('lender_confirmation_ref', 'Enter the lender confirmation reference (sanction letter no., email ref, UTR).');
            $upd += ['lender_confirmation_ref' => $d['lender_confirmation_ref'], 'confirmed_by' => Auth::id(), 'confirmed_at' => date('Y-m-d H:i:s')];
        }
        if ($status === 'sanctioned') {
            foreach (['sanctioned_amount', 'interest_rate', 'tenure_months', 'sanction_date'] as $f) if (empty($d[$f])) throw ValidationException::one($f, 'Required for sanction.');
            $upd += ['sanctioned_amount' => $d['sanctioned_amount'], 'interest_rate' => $d['interest_rate'], 'tenure_months' => $d['tenure_months'], 'sanction_date' => $d['sanction_date'],
                'processing_fee' => $d['processing_fee'] ?? null, 'emi' => $d['emi'] ?: self::emi($d['sanctioned_amount'], $d['interest_rate'], (int) $d['tenure_months']), 'sanction_letter_file_id' => $fileId, 'bank_reference_no' => $d['bank_reference_no'] ?: $bs['bank_reference_no']];
        }
        if ($status === 'disbursed') {
            foreach (['disbursed_amount', 'disbursement_date'] as $f) if (empty($d[$f])) throw ValidationException::one($f, 'Required for disbursement.');
            if (M::cmp($d['disbursed_amount'], $bs['sanctioned_amount'] ?? 0) > 0) throw ValidationException::one('disbursed_amount', 'Disbursed amount cannot exceed the sanctioned amount (' . M::format($bs['sanctioned_amount']) . ').');
            if ($d['disbursement_date'] > date('Y-m-d')) throw ValidationException::one('disbursement_date', 'Disbursement date cannot be in the future.');
            $upd += ['disbursed_amount' => $d['disbursed_amount'], 'disbursement_date' => $d['disbursement_date'], 'disbursement_utr' => $d['disbursement_utr'] ?? null, 'disbursement_proof_file_id' => $fileId];
        }
        if ($status === 'rejected') {
            if (empty($d['rejection_reason'])) throw ValidationException::one('rejection_reason', 'Enter the lender\'s rejection reason.');
            $upd['rejection_reason'] = $d['rejection_reason'];
        }
        DB::transaction(function () use ($bs, $status, $upd, $d, $fileId) {
            // Serialise changes per application and make sure the submission was not changed meanwhile.
            DB::one('SELECT id FROM loan_applications WHERE id = ? FOR UPDATE', [$bs['loan_application_id']]);
            $current = DB::value('SELECT status FROM bank_submissions WHERE id = ? FOR UPDATE', [$bs['id']]);
            if ($current !== $bs['status']) throw ValidationException::one('status', 'This submission was just updated by someone else. Reload the page and try again.');
            if (in_array($status, ['sanctioned', 'disbursed'], true)
                && DB::value("SELECT COUNT(*) FROM bank_submissions WHERE loan_application_id = ? AND id <> ? AND status = 'disbursed'", [$bs['loan_application_id'], $bs['id']])) {
                throw ValidationException::one('status', 'This application is already disbursed through another lender; a second sanction or disbursal cannot be recorded.');
            }
            DB::update('bank_submissions', $upd, 'id = ?', [$bs['id']]);
            DB::insert('bank_submission_history', ['bank_submission_id' => $bs['id'], 'from_status' => $bs['status'], 'to_status' => $status, 'changed_by' => Auth::id(), 'remarks' => $d['remarks'] ?? $d['rejection_reason'] ?? null, 'file_id' => $fileId, 'created_at' => date('Y-m-d H:i:s')]);
            $appId = (int) $bs['loan_application_id'];
            $bank = DB::value('SELECT name FROM bank_partners WHERE id = ?', [$bs['bank_partner_id']]);
            if ($status === 'under_review') self::advanceTo($appId, 'under_bank_review', $bank . ' reviewing');
            if ($status === 'additional_docs') {
                $app = DB::find('loan_applications', $appId);
                $t = DB::one("SELECT * FROM workflow_stages WHERE code = 'additional_docs_required'");
                if ($t && (int) $app['stage_id'] !== (int) $t['id']) self::changeStage($app, (int) $t['id'], $bank . ': ' . ($d['remarks'] ?: 'additional documents requested'), null, true);
            }
            if ($status === 'sanctioned') {
                DB::update('loan_applications', ['sanctioned_amount' => $upd['sanctioned_amount'], 'interest_rate' => $upd['interest_rate'], 'tenure_months' => $upd['tenure_months'], 'emi' => $upd['emi'], 'processing_fee' => $upd['processing_fee'], 'sanction_date' => $upd['sanction_date'], 'final_bank_submission_id' => $bs['id']], 'id = ?', [$appId]);
                self::advanceTo($appId, 'sanctioned', 'Sanctioned by ' . $bank . ' (ref ' . $upd['lender_confirmation_ref'] . ')');
            }
            if ($status === 'disbursed') {
                DB::update('loan_applications', ['disbursed_amount' => $upd['disbursed_amount'], 'disbursement_date' => $upd['disbursement_date'], 'final_bank_submission_id' => $bs['id']], 'id = ?', [$appId]);
                self::advanceTo($appId, 'disbursed', 'Disbursed by ' . $bank . ' (ref ' . $upd['lender_confirmation_ref'] . ')');
                Notifier::toPermission('commissions.calculate', 'commission', 'Disbursement recorded — calculate commissions', DB::value('SELECT application_no FROM loan_applications WHERE id = ?', [$appId]) . ' · ' . M::format($upd['disbursed_amount']), '/loans/' . $appId);
            }
            Audit::log('lender_' . $status, 'bank_submissions', (int) $bs['id'], ['status' => $bs['status']], $upd);
        });
    }

    /** Required document types for the product and their upload/verification state for the application. */
    public static function checklist(array $app): array
    {
        return DB::all("SELECT dt.id, dt.name, lpd.is_mandatory,
                (SELECT d.status FROM loan_documents d WHERE d.document_type_id = dt.id AND d.deleted_at IS NULL AND d.status <> 'superseded' AND (d.loan_application_id = ? OR d.customer_id = ?) ORDER BY d.version DESC LIMIT 1) AS doc_status
            FROM loan_product_documents lpd JOIN document_types dt ON dt.id = lpd.document_type_id WHERE lpd.loan_product_id = ? ORDER BY lpd.is_mandatory DESC, dt.sort_order", [$app['id'], $app['customer_id'], $app['loan_product_id']]);
    }
}
