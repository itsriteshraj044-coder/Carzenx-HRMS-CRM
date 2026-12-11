<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Resources\RtoRequests;

/** RTO service workflow (internal tracking only; no government system integration). */
final class RtoController extends Controller
{
    private const SCOPE = ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']];
    private const FLOW = ['new' => ['documents_pending', 'in_progress', 'on_hold', 'cancelled'], 'documents_pending' => ['in_progress', 'on_hold', 'cancelled'], 'in_progress' => ['documents_pending', 'submitted_to_rto', 'on_hold', 'cancelled'],
        'submitted_to_rto' => ['completed', 'in_progress', 'on_hold'], 'on_hold' => ['documents_pending', 'in_progress', 'submitted_to_rto', 'cancelled'], 'completed' => [], 'cancelled' => []];

    public function statusForm(int $id): void
    {
        $r = Scope::assert('rto_requests', $id, self::SCOPE);
        $opts = array_intersect_key(RtoRequests::STATUSES, array_flip(self::FLOW[$r['status']]));
        $this->form('Update RTO request ' . $r['request_no'], '/rto-requests/' . $id . '/status', [
            'status' => ['label' => 'New status', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'external_reference' => ['label' => 'External reference (manual)'],
            'amount_received' => ['label' => 'Amount received to date (₹)', 'type' => 'money'],
            'remarks' => ['label' => 'Remarks', 'type' => 'textarea', 'required' => true],
        ], $r, ['optionsMap' => ['status' => $opts], 'submit' => 'Update', 'intro' => $opts ? '' : '<p class="mb-3 text-sm text-ink-500">This request is closed.</p>']);
    }

    public function status(int $id): void
    {
        $r = Scope::assert('rto_requests', $id, self::SCOPE);
        $d = Validator::validate(Request::all(), ['status' => 'required|in:' . implode(',', array_keys(RtoRequests::STATUSES)), 'external_reference' => 'nullable|len:60', 'amount_received' => 'nullable|money', 'remarks' => 'required|len:1000']);
        if (!in_array($d['status'], self::FLOW[$r['status']], true)) throw ValidationException::one('status', 'This status change is not allowed.');
        if ($d['status'] === 'completed' && !DB::value('SELECT COUNT(*) FROM rto_documents WHERE rto_request_id = ? AND is_completion_document = 1', [$id])) throw ValidationException::one('status', 'Upload the completion document (e.g. updated RC / NOC) before marking completed.');
        DB::transaction(function () use ($r, $d, $id) {
            DB::update('rto_requests', ['status' => $d['status'], 'external_reference' => $d['external_reference'] ?? $r['external_reference'], 'amount_received' => $d['amount_received'] ?? $r['amount_received'], 'completed_at' => $d['status'] === 'completed' ? date('Y-m-d H:i:s') : null], 'id = ?', [$id]);
            DB::insert('rto_request_history', ['rto_request_id' => $id, 'from_status' => $r['status'], 'to_status' => $d['status'], 'remarks' => $d['remarks'], 'changed_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            Audit::log('status', 'rto-requests', $id, ['status' => $r['status']], $d);
        });
        Response::success('RTO request updated.', '/rto-requests/' . $id);
    }

    public function documentForm(int $id): void
    {
        Scope::assert('rto_requests', $id, self::SCOPE);
        $this->form('Upload RTO document', '/rto-requests/' . $id . '/documents', [
            'document_type_id' => ['label' => 'Document type', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'is_completion_document' => ['label' => 'This is a completion document (updated RC, NOC, receipt)', 'type' => 'bool', 'col' => 'full'],
            'file' => ['label' => 'File', 'type' => 'file', 'required' => true, 'col' => 'full'],
        ], [], ['optionsMap' => ['document_type_id' => DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('customer','any') ORDER BY sort_order")], 'submit' => 'Upload']);
    }

    public function uploadDocument(int $id): void
    {
        Scope::assert('rto_requests', $id, self::SCOPE);
        $d = Validator::validate(Request::all(), ['document_type_id' => 'required|int|exists:document_types', 'is_completion_document' => 'bool']);
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        $did = DB::insert('rto_documents', $d + ['rto_request_id' => $id, 'file_id' => Files::store($file, 'rto-docs'), 'uploaded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
        Audit::log('upload', 'rto_documents', $did);
        Response::success('Document uploaded.', '/rto-requests/' . $id);
    }

    public function viewDocument(int $id): void
    {
        $d = DB::one('SELECT * FROM rto_documents WHERE id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('rto_requests', (int) $d['rto_request_id'], self::SCOPE);
        Audit::log('document_view', 'rto_documents', $id);
        Files::serve((int) $d['file_id']);
    }

    public function checklists(): void
    {
        $types = DB::all("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('customer','any') ORDER BY sort_order");
        $sel = [];
        foreach (DB::all('SELECT * FROM rto_service_checklists') as $c) $sel[$c['service_type']][$c['document_type_id']] = true;
        $h = '<form method="post" action="' . e(url('/settings/rto-checklists')) . '" data-ajax>' . csrf_field() . '<div class="grid gap-4 p-4 md:grid-cols-2">';
        foreach (RtoRequests::SERVICES as $svc => $label) {
            $h .= '<fieldset class="rounded-xl border border-ink-100 p-4 dark:border-ink-800"><legend class="px-1 text-sm font-semibold">' . e($label) . '</legend><div class="grid grid-cols-1 gap-1 sm:grid-cols-2">';
            foreach ($types as $t) $h .= '<label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" name="c[' . e($svc) . '][]" value="' . (int) $t['id'] . '"' . checked(isset($sel[$svc][$t['id']])) . '>' . e($t['name']) . '</label>';
            $h .= '</div></fieldset>';
        }
        $h .= '</div><div class="flex justify-end border-t border-ink-100 p-4 dark:border-ink-800"><button class="btn-primary" type="submit">Save checklists</button></div></form>';
        $this->list('RTO document checklists', $h, ['subtitle' => 'Documents required for each RTO service type.', 'crumbs' => ['RTO services' => '/rto-requests', 'Checklists' => null]]);
    }

    public function saveChecklists(): void
    {
        $c = Request::arr('c');
        DB::transaction(function () use ($c) {
            DB::query('DELETE FROM rto_service_checklists');
            foreach ($c as $svc => $ids) {
                if (!isset(RtoRequests::SERVICES[$svc]) || !is_array($ids)) continue;
                foreach ($ids as $tid) DB::query('INSERT IGNORE INTO rto_service_checklists (service_type, document_type_id) VALUES (?, ?)', [$svc, (int) $tid]);
            }
        });
        Audit::log('update', 'rto_checklists');
        Response::success('Checklists saved.', '/settings/rto-checklists');
    }
}
