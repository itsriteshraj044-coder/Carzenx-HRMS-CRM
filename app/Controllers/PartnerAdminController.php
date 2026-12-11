<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\Pdf;

/** Staff-side actions on DSA partners and dealers: approval, portal login, documents, statements. */
final class PartnerAdminController extends Controller
{
    private const SCOPE = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];

    private function meta(string $kind): array
    {
        return match ($kind) {
            'dsa' => ['table' => 'dsa_partners', 'slug' => 'dsa-partners', 'perm' => 'dsa', 'name' => 'name', 'code' => 'dsa_code', 'role' => 'dsa_partner', 'fk' => 'dsa_partner_id'],
            'dealer' => ['table' => 'dealers', 'slug' => 'dealers', 'perm' => 'dealers', 'name' => 'showroom_name', 'code' => 'dealer_code', 'role' => 'dealer_partner', 'fk' => 'dealer_id'],
            default => throw new HttpException(404),
        };
    }

    private function find(string $kind, int $id): array
    {
        $m = $this->meta($kind);
        Auth::authorize($m['perm'] . '.view');
        return Scope::assert($m['table'], $id, self::SCOPE) + ['_m' => $m];
    }

    public function approve(string $kind, int $id): void
    {
        $p = $this->find($kind, $id);
        Auth::authorize($p['_m']['perm'] . '.approve');
        if ($p['status'] !== 'pending') throw ValidationException::one('_', 'Only pending registrations can be approved.');
        $upd = ['status' => 'active', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s')];
        if ($kind === 'dsa') $upd['verification_status'] = 'verified';
        DB::update($p['_m']['table'], $upd, 'id = ?', [$id]);
        Audit::log('approve', $p['_m']['slug'], $id);
        Response::success('Partner approved and activated.', '/' . $p['_m']['slug'] . '/' . $id);
    }

    public function reject(string $kind, int $id): void
    {
        $p = $this->find($kind, $id);
        Auth::authorize($p['_m']['perm'] . '.approve');
        $reason = Request::str('reason');
        if ($reason === '') throw ValidationException::one('reason', 'Give a reason.');
        $upd = $kind === 'dsa' ? ['status' => 'inactive', 'verification_status' => 'rejected', 'rejection_reason' => $reason] : ['status' => 'rejected', 'notes' => trim(($p['notes'] ?? '') . "\nRejected: " . $reason)];
        DB::update($p['_m']['table'], $upd, 'id = ?', [$id]);
        Audit::log('reject', $p['_m']['slug'], $id, null, ['reason' => $reason]);
        Response::success('Registration rejected.', '/' . $p['_m']['slug'] . '/' . $id);
    }

    public function createLogin(string $kind, int $id): void
    {
        $p = $this->find($kind, $id);
        $m = $p['_m'];
        if ($p['status'] !== 'active') throw ValidationException::one('_', 'Approve the partner first.');
        $email = mb_strtolower((string) $p['email']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw ValidationException::one('_', 'Add a valid email to the partner profile first.');
        if (DB::value('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) throw ValidationException::one('_', 'A login with this email already exists.');
        $temp = UserController::tempPassword();
        DB::transaction(function () use ($p, $m, $email, $temp, $id) {
            $uid = DB::insert('users', ['name' => $p[$m['name']], 'email' => $email, 'mobile' => $p['mobile'], 'password_hash' => password_hash($temp, PASSWORD_DEFAULT), 'status' => 'active', 'must_change_password' => 1,
                'branch_id' => $p['branch_id'], $m['fk'] => $id, 'created_by' => Auth::id()]);
            DB::query('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE slug = ?', [$uid, $m['role']]);
            Audit::log('create_portal_login', $m['slug'], $id, null, ['email' => $email]);
        });
        $mailed = UserController::sendWelcome($email, (string) $p[$m['name']], $temp);
        Response::success($mailed ? 'Portal login created and emailed to the partner.' : "Portal login created. Temporary password: {$temp} — share it securely.", '/' . $m['slug'] . '/' . $id);
    }

    public function documentForm(string $kind, int $id): void
    {
        $this->find($kind, $id);
        $this->form('Upload partner document', '/partners/' . $kind . '/' . $id . '/documents', [
            'document_type_id' => ['label' => 'Document type', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'expiry_date' => ['label' => 'Expiry / validity date', 'type' => 'date'],
            'file' => ['label' => 'File', 'type' => 'file', 'required' => true, 'col' => 'full'],
        ], [], ['optionsMap' => ['document_type_id' => DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('partner','any') ORDER BY sort_order")], 'submit' => 'Upload']);
    }

    public function uploadDocument(string $kind, int $id): void
    {
        $p = $this->find($kind, $id);
        $d = Validator::validate(Request::all(), ['document_type_id' => 'required|int|exists:document_types', 'expiry_date' => 'nullable|date']);
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        $did = DB::insert('partner_documents', $d + ['partner_type' => $kind, 'partner_id' => $id, 'file_id' => Files::store($file, 'partner-docs'), 'uploaded_by' => Auth::id()]);
        Audit::log('upload', 'partner_documents', $did);
        Response::success('Document uploaded.', '/' . $p['_m']['slug'] . '/' . $id);
    }

    public function viewDocument(int $id): void
    {
        $d = DB::one('SELECT * FROM partner_documents WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        if ($d['partner_type'] === 'distributor') { Auth::authorize('distributors.view'); } else $this->find($d['partner_type'], (int) $d['partner_id']);
        Audit::log('document_view', 'partner_documents', $id);
        Files::serve((int) $d['file_id']);
    }

    public function reviewDocument(int $id): void
    {
        $d = DB::one('SELECT * FROM partner_documents WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $this->find($d['partner_type'], (int) $d['partner_id']);
        $dec = Request::str('decision');
        if (!in_array($dec, ['verified', 'rejected'], true)) throw ValidationException::one('decision', 'Invalid decision.');
        DB::update('partner_documents', ['status' => $dec, 'verified_by' => Auth::id(), 'verified_at' => date('Y-m-d H:i:s'), 'remarks' => Request::str('remarks') ?: null], 'id = ?', [$id]);
        Audit::log('document_' . $dec, 'partner_documents', $id);
        Response::success('Document ' . $dec . '.', '/' . $this->meta($d['partner_type'])['slug'] . '/' . $d['partner_id']);
    }

    /** Commission statement PDF for a partner over a period. Also used by the partner portal. */
    public static function statementPdf(string $kind, int $id, string $from, string $to): string
    {
        $m = (new self())->meta($kind);
        $p = DB::find($m['table'], $id) ?? throw new HttpException(404);
        $rows = DB::all("SELECT c.*, la.application_no, cu.name AS customer FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id JOIN customers cu ON cu.id = la.customer_id
            WHERE c.party_type = ? AND c.party_id = ? AND c.direction = 'payable' AND c.status NOT IN ('cancelled') AND c.disbursement_date BETWEEN ? AND ? ORDER BY c.disbursement_date", [$kind, $id, $from, $to]);
        $tot = ['base' => '0', 'gross' => '0', 'tds' => '0', 'adj' => '0', 'net' => '0'];
        $h = '<h1>Commission statement</h1><p class="meta">' . e($p[$m['name']] . ' (' . $p[$m['code']] . ')') . ' · ' . e(fmt_date($from) . ' – ' . fmt_date($to)) . '</p><table><thead><tr><th>Date</th><th>Application</th><th>Customer</th><th class="right">Disbursed</th><th class="right">Gross</th><th class="right">TDS</th><th class="right">Adj.</th><th class="right">Net</th><th>Status</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $tot = ['base' => M::add($tot['base'], $r['base_amount']), 'gross' => M::add($tot['gross'], $r['gross_amount']), 'tds' => M::add($tot['tds'], $r['tds_amount']), 'adj' => M::add($tot['adj'], $r['adjustments_total']), 'net' => M::add($tot['net'], $r['net_amount'])];
            $h .= '<tr><td>' . e(fmt_date($r['disbursement_date'])) . '</td><td>' . e($r['application_no']) . '</td><td>' . e($r['customer']) . '</td><td class="right">' . e(M::format($r['base_amount'])) . '</td><td class="right">' . e(M::format($r['gross_amount'])) . '</td><td class="right">' . e(M::format($r['tds_amount'])) . '</td><td class="right">' . e(M::format($r['adjustments_total'])) . '</td><td class="right">' . e(M::format($r['net_amount'])) . '</td><td>' . e(humanize($r['status'])) . '</td></tr>';
        }
        $h .= '<tr class="total"><td colspan="3">Total (' . count($rows) . ' cases)</td><td class="right">' . e(M::format($tot['base'])) . '</td><td class="right">' . e(M::format($tot['gross'])) . '</td><td class="right">' . e(M::format($tot['tds'])) . '</td><td class="right">' . e(M::format($tot['adj'])) . '</td><td class="right">' . e(M::format($tot['net'])) . '</td><td></td></tr></tbody></table>';
        $paid = DB::all("SELECT * FROM payouts WHERE party_type = ? AND party_id = ? AND status = 'paid' AND paid_at BETWEEN ? AND ? ORDER BY paid_at", [$kind, $id, $from, $to]);
        if ($paid) {
            $h .= '<h2>Payouts made in period</h2><table><thead><tr><th>Payout</th><th>Paid on</th><th>Reference</th><th class="right">Net paid</th></tr></thead><tbody>';
            foreach ($paid as $po) $h .= '<tr><td>' . e($po['payout_no']) . '</td><td>' . e(fmt_date($po['paid_at'])) . '</td><td>' . e($po['payment_reference']) . '</td><td class="right">' . e(M::format($po['net_amount'])) . '</td></tr>';
            $h .= '</tbody></table>';
        }
        return Pdf::render($h, 'landscape');
    }

    public function statement(string $kind, int $id): void
    {
        $p = $this->find($kind, $id);
        $from = Request::str('from', date('Y-m-01', strtotime('-2 months')));
        $to = Request::str('to', date('Y-m-d'));
        if (!strtotime($from) || !strtotime($to)) throw ValidationException::one('from', 'Invalid dates.');
        Audit::log('statement', $p['_m']['slug'], $id);
        Response::stream(self::statementPdf($kind, $id, $from, $to), $kind . '-statement-' . $p[$p['_m']['code']] . '.pdf', 'application/pdf');
    }
}
