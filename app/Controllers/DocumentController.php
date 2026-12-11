<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\LoanService;

/**
 * Customer / loan documents. Files live outside the web root and are streamed only after
 * scope + permission checks; sensitive types additionally need documents.sensitive. Every access is audited.
 */
final class DocumentController extends Controller
{
    /** Loads a document and verifies the user can see its customer / application / lead. */
    private function find(int $id): array
    {
        $d = DB::one('SELECT d.*, t.name AS type_name, t.is_sensitive FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.id = ? AND d.deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $this->assertParent($d['loan_application_id'] ? (int) $d['loan_application_id'] : null, $d['customer_id'] ? (int) $d['customer_id'] : null, $d['lead_id'] ? (int) $d['lead_id'] : null);
        return $d;
    }

    private function assertParent(?int $appId, ?int $customerId, ?int $leadId): void
    {
        if ($appId) { Scope::assert('loan_applications', $appId, LoanService::SCOPE); return; }
        if ($customerId) { Scope::assert('customers', $customerId, CustomerController::SCOPE); return; }
        if ($leadId) { Scope::assert('leads', $leadId, \App\Services\LeadService::SCOPE); return; }
        throw new HttpException(404);
    }

    public function index(): void
    {
        [$wc, $pc] = Scope::where('c', CustomerController::SCOPE);
        [$wa, $pa] = Scope::where('la', LoanService::SCOPE);
        $where = "d.deleted_at IS NULL AND d.status <> 'superseded' AND ((d.customer_id IS NOT NULL AND d.customer_id IN (SELECT c.id FROM customers c WHERE {$wc})) OR (d.loan_application_id IS NOT NULL AND d.loan_application_id IN (SELECT la.id FROM loan_applications la WHERE {$wa})))";
        $p = [...$pc, ...$pa];
        $status = Request::str('status');
        if ($status !== '') { $where .= ' AND d.status = ?'; $p[] = $status; }
        if (Request::int('document_type_id')) { $where .= ' AND d.document_type_id = ?'; $p[] = Request::int('document_type_id'); }
        if (Request::str('expiring') === '1') { $where .= ' AND d.expiry_date IS NOT NULL AND d.expiry_date <= ?'; $p[] = date('Y-m-d', strtotime('+30 days')); }
        if (($q = Request::str('q')) !== '') { $where .= ' AND (c.name LIKE ? OR c.mobile LIKE ? OR la.application_no LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT d.*, t.name AS type_name, t.is_sensitive, c.name AS customer, la.application_no, u.name AS uploader',
            "FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id LEFT JOIN customers c ON c.id = d.customer_id LEFT JOIN loan_applications la ON la.id = d.loan_application_id LEFT JOIN users u ON u.id = d.uploaded_by WHERE {$where}", $p, "d.status = 'pending' DESC, d.id DESC");
        $canVerify = can('documents.verify');
        $body = data_table($rows, [
            'doc' => ['Document', fn($d) => '<span class="font-semibold">' . e($d['type_name']) . '</span> <span class="text-xs text-ink-500">v' . (int) $d['version'] . '</span>' . ((int) $d['is_sensitive'] ? ' ' . badge('info', 'Sensitive') : '') . '<div class="text-xs text-ink-500">by ' . e($d['uploader'] ?? humanize($d['uploaded_via'])) . ' · ' . e(time_ago($d['created_at'])) . '</div>'],
            'whose' => ['Customer / application', fn($d) => e($d['customer'] ?? '—') . ($d['application_no'] ? '<div class="text-xs"><a class="link" href="' . e(url('/loans/' . $d['loan_application_id'])) . '">' . e($d['application_no']) . '</a></div>' : '')],
            'status' => ['Status', fn($d) => badge($d['status']) . ($d['remarks'] ? '<div class="text-xs text-ink-500">' . e($d['remarks']) . '</div>' : '')],
            'exp' => ['Expiry', fn($d) => $d['expiry_date'] ? '<span class="' . ($d['expiry_date'] < date('Y-m-d') ? 'font-semibold text-red-600' : '') . '">' . e(fmt_date($d['expiry_date'])) . '</span>' : '—'],
            'act' => ['', fn($d) => '<div class="flex justify-end gap-1">' . (can('documents.download') ? '<a class="btn-ghost btn-sm" target="_blank" rel="noopener" href="' . e(url('/documents/' . $d['id'] . '/view')) . '">View</a>' : '')
                . ($canVerify && $d['status'] === 'pending' ? post_button('Verify', '/documents/' . $d['id'] . '/review', 'btn-ghost btn-sm text-emerald-700', '', ['fields' => ['decision' => 'verified'], 'ajax' => true])
                . post_button('Reject', '/documents/' . $d['id'] . '/review', 'btn-ghost btn-sm text-red-600', '', ['fields' => ['decision' => 'rejected'], 'ajax' => true, 'confirm' => 'Reject this document?', 'input' => 'remarks', 'input_label' => 'Reason', 'required' => true]) : '')
                . (can('documents.delete') ? post_button('Delete', '/documents/' . $d['id'] . '/delete', 'btn-ghost btn-sm text-ink-400', '', ['ajax' => true, 'confirm' => 'Delete this document?', 'danger' => true]) : '') . '</div>'],
        ], null, 'docs', empty_state('No documents', 'Documents uploaded to customers and applications appear here.', 'folder-lock')) . ($rows ? pagination($total, $page, $per) : '');
        $filters = $this->search('Customer, mobile, application') . $this->select('status', ['pending' => 'Pending verification', 'verified' => 'Verified', 'rejected' => 'Rejected', 'expired' => 'Expired'], 'Any status')
            . $this->select('document_type_id', DB::pairs("SELECT id, name FROM document_types WHERE applies_to IN ('customer','any') ORDER BY sort_order"), 'All types') . $this->select('expiring', ['1' => 'Expiring in 30 days / expired'], 'Any expiry');
        $this->list('Customer documents', $body, ['subtitle' => 'Stored privately; every view is audited.', 'filters' => $filters, 'actions' => can('documents.upload') ? btn_link('Upload', '/documents/upload', 'upload', 'btn-primary', ['data-slideover' => '', 'data-title' => 'Upload document']) : '', 'crumbs' => ['Documents' => null]]);
    }

    public function uploadForm(): void
    {
        $hidden = array_filter(['loan_application_id' => Request::int('loan_application_id'), 'customer_id' => Request::int('customer_id'), 'lead_id' => Request::int('lead_id')]);
        $fields = [];
        if (!$hidden) {
            [$w, $p] = Scope::where('c', CustomerController::SCOPE);
            $fields['customer_id'] = ['label' => 'Customer', 'type' => 'select', 'required' => true, 'col' => 'full'];
            $opts = ['customer_id' => DB::pairs("SELECT c.id, CONCAT(c.name, ' · ', c.mobile) FROM customers c WHERE c.deleted_at IS NULL AND {$w} ORDER BY c.id DESC LIMIT 1000", $p)];
        }
        $fields += [
            'document_type_id' => ['label' => 'Document type', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'expiry_date' => ['label' => 'Expiry date (if applicable)', 'type' => 'date'],
            'remarks' => ['label' => 'Remarks'],
            'file' => ['label' => 'File (PDF / JPG / PNG)', 'type' => 'file', 'required' => true, 'col' => 'full'],
        ];
        $opts['document_type_id'] = DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('customer','any') ORDER BY sort_order");
        $this->form('Upload document', '/documents/upload', $fields, [], ['optionsMap' => $opts, 'hidden' => $hidden, 'submit' => 'Upload', 'back' => '/documents',
            'intro' => '<p class="mb-4 text-xs text-ink-500">Collect only documents needed for the loan. Do not upload full Aadhaar numbers unless masked; PAN and identity documents are marked sensitive.</p>']);
    }

    public function upload(): void
    {
        $d = Validator::validate(Request::all(), ['loan_application_id' => 'nullable|int', 'customer_id' => 'nullable|int', 'lead_id' => 'nullable|int', 'document_type_id' => 'required|int|exists:document_types', 'expiry_date' => 'nullable|date', 'remarks' => 'nullable|len:500']);
        $this->assertParent($d['loan_application_id'], $d['customer_id'], $d['lead_id']);
        if ($d['loan_application_id'] && !$d['customer_id']) $d['customer_id'] = (int) DB::value('SELECT customer_id FROM loan_applications WHERE id = ?', [$d['loan_application_id']]);
        if ($d['lead_id'] && !$d['customer_id']) $d['customer_id'] = DB::value('SELECT customer_id FROM leads WHERE id = ?', [$d['lead_id']]) ?: null;
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        $id = self::store($d, $file, 'staff');
        $back = $d['loan_application_id'] ? '/loans/' . $d['loan_application_id'] : ($d['lead_id'] ? '/leads/' . $d['lead_id'] : '/customers/' . $d['customer_id'] . '/360');
        Response::success('Document uploaded (v' . DB::value('SELECT version FROM loan_documents WHERE id = ?', [$id]) . ').', $back);
    }

    /** Shared by staff upload and partner portal upload. Handles versioning. */
    public static function store(array $d, array $file, string $via): int
    {
        return DB::transaction(function () use ($d, $file, $via) {
            $fid = Files::store($file, 'customer-docs');
            $prev = DB::one("SELECT id, version FROM loan_documents WHERE document_type_id = ? AND deleted_at IS NULL AND status <> 'superseded' AND ((customer_id IS NOT NULL AND customer_id = ?) OR (lead_id IS NOT NULL AND lead_id = ?)) ORDER BY version DESC LIMIT 1",
                [$d['document_type_id'], $d['customer_id'] ?? 0, $d['lead_id'] ?? 0]);
            if ($prev) DB::update('loan_documents', ['status' => 'superseded'], 'id = ?', [$prev['id']]);
            $id = DB::insert('loan_documents', ['customer_id' => $d['customer_id'] ?: null, 'lead_id' => $d['lead_id'] ?? null, 'loan_application_id' => $d['loan_application_id'] ?? null, 'document_type_id' => $d['document_type_id'], 'file_id' => $fid,
                'version' => $prev ? (int) $prev['version'] + 1 : 1, 'previous_id' => $prev['id'] ?? null, 'status' => 'pending', 'expiry_date' => $d['expiry_date'] ?? null, 'remarks' => $d['remarks'] ?? null, 'uploaded_by' => Auth::id(), 'uploaded_via' => $via]);
            if (!empty($d['lead_id'])) \App\Services\LeadService::activity((int) $d['lead_id'], 'document', 'Document uploaded: ' . DB::value('SELECT name FROM document_types WHERE id = ?', [$d['document_type_id']]));
            Audit::log('upload', 'documents', $id, null, ['type' => $d['document_type_id'], 'via' => $via]);
            return $id;
        });
    }

    private function serve(int $id, bool $inline): never
    {
        $d = $this->find($id);
        if ((int) $d['is_sensitive'] && !Auth::can('documents.sensitive')) throw new HttpException(403, 'This is a sensitive identity document. You need sensitive-document access.');
        Audit::log($inline ? 'document_view' : 'document_download', 'documents', $id, null, null, $d['type_name']);
        Files::serve((int) $d['file_id'], $inline);
    }

    public function view(int $id): void { $this->serve($id, true); }
    public function download(int $id): void { $this->serve($id, false); }

    public function review(int $id): void
    {
        $d = $this->find($id);
        $decision = Request::str('decision');
        if (!in_array($decision, ['verified', 'rejected'], true)) throw ValidationException::one('decision', 'Invalid decision.');
        if ($d['status'] !== 'pending') throw ValidationException::one('decision', 'Only pending documents can be reviewed.');
        $remarks = Request::str('remarks');
        if ($decision === 'rejected' && $remarks === '') throw ValidationException::one('remarks', 'Give a reason for rejection.');
        DB::update('loan_documents', ['status' => $decision, 'verified_by' => Auth::id(), 'verified_at' => date('Y-m-d H:i:s'), 'remarks' => $remarks ?: $d['remarks']], 'id = ?', [$id]);
        Audit::log('document_' . $decision, 'documents', $id, ['status' => 'pending'], ['status' => $decision, 'remarks' => $remarks]);
        if ($decision === 'rejected' && $d['uploaded_by'] && (int) $d['uploaded_by'] !== Auth::id()) Notifier::send((int) $d['uploaded_by'], 'documents_missing', 'Document rejected: ' . $d['type_name'], $remarks, $d['loan_application_id'] ? '/loans/' . $d['loan_application_id'] : '/documents');
        Response::success('Document ' . $decision . '.', '/documents');
    }

    public function destroy(int $id): void
    {
        $d = $this->find($id);
        DB::update('loan_documents', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        Audit::log('delete', 'documents', $id, $d, null);
        Response::success('Document deleted.', '/documents');
    }
}
