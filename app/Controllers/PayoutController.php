<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\CommissionService;
use App\Services\Pdf;

/**
 * Partner / employee payouts built from approved payable commissions.
 * Duplicate protection: a commission can sit in only one unsettled payout (unique active_key),
 * payout amounts are the commission's outstanding balance, and payment references are unique per party type.
 */
final class PayoutController extends Controller
{
    private const PARTIES = ['dsa' => 'DSA', 'dealer' => 'Dealer', 'distributor' => 'Distributor', 'employee' => 'Employee', 'team_leader' => 'Team leader', 'branch' => 'Branch'];

    public function index(): void
    {
        $where = '1=1';
        $p = [];
        foreach (['status', 'party_type'] as $c) if (Request::str($c) !== '') { $where .= " AND p.{$c} = ?"; $p[] = Request::str($c); }
        if (($q = Request::str('q')) !== '') { $where .= ' AND (p.payout_no LIKE ? OR p.party_name LIKE ? OR p.payment_reference LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT p.*', "FROM payouts p WHERE {$where}", $p, 'p.id DESC');
        $ready = DB::all("SELECT c.party_type, c.party_id, c.party_name, COUNT(*) n, SUM(c.net_amount) amt FROM commissions c LEFT JOIN payout_items pi ON pi.active_key = c.id
            WHERE c.direction = 'payable' AND c.status = 'approved' AND pi.id IS NULL GROUP BY c.party_type, c.party_id, c.party_name ORDER BY amt DESC LIMIT 20");
        $readyHtml = $ready ? '<div class="card mb-5"><div class="card-header"><h2 class="card-title">Ready for payout</h2><span class="text-xs text-ink-500">Approved commissions not yet in a payout</span></div>' . data_table($ready, [
            'p' => ['Party', fn($r) => e($r['party_name']) . '<div class="text-xs text-ink-500">' . e(self::PARTIES[$r['party_type']] ?? $r['party_type']) . '</div>'], 'n' => ['Commissions', fn($r) => (int) $r['n']], 'a' => ['Approx. net', fn($r) => e(money($r['amt']))],
            'x' => ['', fn($r) => can('payouts.create') ? btn_link('Create payout', '/payouts/create?party_type=' . $r['party_type'] . '&party_id=' . $r['party_id'], 'plus', 'btn-primary btn-sm') : ''],
        ]) . '</div>' : '';
        $body = data_table($rows, [
            'no' => ['Payout', fn($r) => '<span class="font-semibold">' . e($r['payout_no']) . '</span><div class="text-xs text-ink-500">' . e(fmt_date($r['period_from']) . ' – ' . fmt_date($r['period_to'])) . '</div>'],
            'party' => ['Party', fn($r) => e($r['party_name']) . '<div class="text-xs text-ink-500">' . e(self::PARTIES[$r['party_type']]) . '</div>'],
            'gross' => ['Gross', fn($r) => e(money($r['gross_amount']))], 'tds' => ['TDS', fn($r) => e(money($r['tds_amount']))], 'net' => ['Net', fn($r) => '<strong>' . e(money($r['net_amount'])) . '</strong>'],
            'status' => ['Status', fn($r) => badge($r['status']) . ($r['payment_reference'] ? '<div class="text-xs text-ink-500">' . e($r['payment_reference']) . '</div>' : '')],
        ], fn($r) => '/payouts/' . $r['id'], 'po', empty_state('No payouts yet', '', 'wallet')) . ($rows ? pagination($total, $page, $per) : '');
        $filters = $this->search('Payout no., party, reference') . $this->select('status', ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'paid' => 'Paid', 'cancelled' => 'Cancelled'], 'Any status') . $this->select('party_type', self::PARTIES, 'All parties');
        $this->list('Payouts', $body, ['before' => $readyHtml, 'filters' => $filters, 'actions' => can('payouts.create') ? btn_link('New payout', '/payouts/create', 'plus', 'btn-primary') : '', 'crumbs' => ['Payouts' => null]]);
    }

    private function eligible(string $type, int $partyId, ?string $from, ?string $to): array
    {
        $sql = "SELECT c.*, la.application_no FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id LEFT JOIN payout_items pi ON pi.active_key = c.id
                WHERE c.direction = 'payable' AND c.party_type = ? AND c.party_id = ? AND c.status = 'approved' AND pi.id IS NULL
                  AND NOT EXISTS (SELECT 1 FROM commission_adjustments ca WHERE ca.commission_id = c.id AND ca.status = 'pending')";
        $p = [$type, $partyId];
        if ($from) { $sql .= ' AND c.disbursement_date >= ?'; $p[] = $from; }
        if ($to) { $sql .= ' AND c.disbursement_date <= ?'; $p[] = $to; }
        $rows = DB::all($sql . ' ORDER BY c.disbursement_date', $p);
        foreach ($rows as &$r) $r['outstanding'] = CommissionService::outstanding($r);
        return array_values(array_filter($rows, fn($r) => !M::isZero($r['outstanding'])));
    }

    public function create(): void
    {
        $type = Request::str('party_type');
        $pid = Request::int('party_id');
        $from = Request::str('period_from') ?: null;
        $to = Request::str('period_to') ?: null;
        $parties = DB::all("SELECT DISTINCT c.party_type, c.party_id, c.party_name FROM commissions c WHERE c.direction = 'payable' AND c.status = 'approved' ORDER BY c.party_name");
        $sel = '<form method="get" class="card mb-5 grid gap-3 p-4 sm:grid-cols-4"><div class="sm:col-span-2"><label class="label" for="pp">Party</label><select id="pp" class="input" name="party" data-autosubmit>' . '<option value="">Select party with approved commissions…</option>';
        foreach ($parties as $p) { $v = $p['party_type'] . ':' . $p['party_id']; $sel .= '<option value="' . e($v) . '"' . selected($v, $type . ':' . $pid) . '>' . e($p['party_name'] . ' (' . (self::PARTIES[$p['party_type']] ?? $p['party_type']) . ')') . '</option>'; }
        $sel .= '</select></div>' . form_field('period_from', ['label' => 'Disbursed from', 'type' => 'date'], $from) . form_field('period_to', ['label' => 'Disbursed to', 'type' => 'date'], $to) . '<input type="hidden" name="party_type" value="' . e($type) . '"><input type="hidden" name="party_id" value="' . $pid . '"><div class="sm:col-span-4"><button class="btn-secondary" type="submit">Load commissions</button></div></form>';
        if (($party = Request::str('party')) !== '' && str_contains($party, ':')) { [$t, $i] = explode(':', $party); Response::redirect('/payouts/create?' . http_build_query(['party_type' => $t, 'party_id' => (int) $i, 'period_from' => $from, 'period_to' => $to])); }
        $body = '';
        if ($type && $pid) {
            $rows = $this->eligible($type, $pid, $from, $to);
            $body = '<form method="post" action="' . e(url('/payouts')) . '" data-ajax data-bulk-scope>' . csrf_field() . '<input type="hidden" name="party_type" value="' . e($type) . '"><input type="hidden" name="party_id" value="' . $pid . '"><input type="hidden" name="period_from" value="' . e($from) . '"><input type="hidden" name="period_to" value="' . e($to) . '">'
                . data_table($rows, [
                    'sel' => ['<input type="checkbox" class="checkbox" data-bulk-all checked aria-label="All">', fn($c) => '<input type="checkbox" class="checkbox" name="commission_ids[]" value="' . (int) $c['id'] . '" data-bulk-item checked aria-label="Include">'],
                    'no' => ['Commission', fn($c) => e($c['commission_no']) . '<div class="text-xs text-ink-500">' . e($c['application_no']) . ' · ' . e(fmt_date($c['disbursement_date'])) . '</div>'],
                    'g' => ['Gross', fn($c) => e(money($c['gross_amount']))], 't' => ['TDS', fn($c) => e(money($c['tds_amount']))], 'a' => ['Adj.', fn($c) => e(money($c['adjustments_total']))], 'o' => ['Payable now', fn($c) => '<strong>' . e(money($c['outstanding'])) . '</strong>'],
                ], null, 'el', empty_state('No eligible commissions', 'Approved, unpaid commissions for this party appear here.', 'wallet'))
                . ($rows ? '<div class="flex flex-wrap items-end justify-end gap-3 border-t border-ink-100 p-4 dark:border-ink-800">' . form_field('notes', ['label' => 'Notes']) . '<button class="btn-primary" type="submit">Create payout</button></div>' : '') . '</form>';
        }
        $this->list('New payout', $body ?: empty_state('Choose a party', 'Select a partner or employee with approved commissions.', 'wallet'), ['before' => $sel, 'crumbs' => ['Payouts' => '/payouts', 'New' => null]]);
    }

    public function store(): void
    {
        $type = Request::str('party_type');
        $pid = Request::int('party_id');
        if (!isset(self::PARTIES[$type]) || !$pid) throw ValidationException::one('party_type', 'Select a party.');
        $ids = array_map('intval', Request::arr('commission_ids'));
        if (!$ids) throw ValidationException::one('commission_ids', 'Select at least one commission.');
        $id = DB::transaction(function () use ($type, $pid, $ids) {
            $eligible = [];
            foreach ($this->eligible($type, $pid, null, null) as $c) $eligible[(int) $c['id']] = $c;
            $chosen = array_intersect_key($eligible, array_flip($ids));
            if (count($chosen) !== count($ids)) throw ValidationException::one('commission_ids', 'Some commissions are no longer eligible (already in another payout or changed). Reload and try again.');
            $tot = ['gross' => '0', 'tds' => '0', 'adj' => '0', 'net' => '0'];
            $first = reset($chosen);
            $payoutId = DB::insert('payouts', ['payout_no' => Numbering::next('payout'), 'party_type' => $type, 'party_id' => $pid, 'party_name' => $first['party_name'], 'period_from' => Request::str('period_from') ?: min(array_column($chosen, 'disbursement_date')),
                'period_to' => Request::str('period_to') ?: max(array_column($chosen, 'disbursement_date')), 'status' => 'draft', 'notes' => mb_substr(Request::str('notes'), 0, 500) ?: null, 'created_by' => Auth::id()]);
            foreach ($chosen as $c) {
                $firstTime = M::isZero(CommissionService::paidOut((int) $c['id']));
                $item = $firstTime ? ['gross_amount' => $c['gross_amount'], 'tds_amount' => $c['tds_amount'], 'adjustments' => $c['adjustments_total'], 'net_amount' => $c['outstanding']]
                    : ['gross_amount' => '0', 'tds_amount' => '0', 'adjustments' => $c['outstanding'], 'net_amount' => $c['outstanding']];
                try {
                    DB::insert('payout_items', $item + ['payout_id' => $payoutId, 'commission_id' => $c['id'], 'active_key' => $c['id']]);
                } catch (\PDOException $e) {
                    if ($e->getCode() === '23000') throw ValidationException::one('commission_ids', $c['commission_no'] . ' is already in another payout.');
                    throw $e;
                }
                DB::update('commissions', ['status' => 'in_payout'], 'id = ?', [$c['id']]);
                $tot = ['gross' => M::add($tot['gross'], $item['gross_amount']), 'tds' => M::add($tot['tds'], $item['tds_amount']), 'adj' => M::add($tot['adj'], $item['adjustments']), 'net' => M::add($tot['net'], $item['net_amount'])];
            }
            if (M::cmp($tot['net'], 0) <= 0) throw ValidationException::one('commission_ids', 'Net payout must be positive. Include more commissions to offset clawbacks.');
            DB::update('payouts', ['gross_amount' => $tot['gross'], 'tds_amount' => $tot['tds'], 'adjustments' => $tot['adj'], 'net_amount' => $tot['net']], 'id = ?', [$payoutId]);
            Audit::log('create', 'payouts', $payoutId, null, ['commissions' => array_keys($chosen), 'net' => $tot['net']]);
            return $payoutId;
        });
        Response::success('Payout created as draft.', '/payouts/' . $id);
    }

    private function find(int $id, bool $lock = false): array
    {
        return DB::one('SELECT * FROM payouts WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]) ?? throw new HttpException(404);
    }

    public function show(int $id): void
    {
        $p = $this->find($id);
        $items = DB::all('SELECT pi.*, c.commission_no, c.disbursement_date, la.application_no, cu.name AS customer FROM payout_items pi JOIN commissions c ON c.id = pi.commission_id JOIN loan_applications la ON la.id = c.loan_application_id JOIN customers cu ON cu.id = la.customer_id WHERE pi.payout_id = ?', [$id]);
        View::show('finance/payout', ['title' => $p['payout_no'], 'p' => $p, 'items' => $items, 'parties' => self::PARTIES,
            'names' => DB::pairs('SELECT id, name FROM users WHERE id IN (?, ?, ?)', [(int) $p['created_by'], (int) $p['approved_by'], 0]), 'crumbs' => ['Payouts' => '/payouts', $p['payout_no'] => null]]);
    }

    /** submit | approve | pay | cancel */
    public function action(int $id): void
    {
        $a = Request::str('action');
        $msg = DB::transaction(function () use ($id, $a) {
            $p = $this->find($id, true);
            switch ($a) {
                case 'submit':
                    Auth::authorize('payouts.create');
                    if ($p['status'] !== 'draft') throw ValidationException::one('action', 'Only drafts can be submitted.');
                    DB::update('payouts', ['status' => 'pending_approval'], 'id = ?', [$id]);
                    Notifier::toPermission('payouts.approve', 'approval_pending', 'Payout awaiting approval', $p['payout_no'] . ' · ' . $p['party_name'] . ' · ' . M::format($p['net_amount']), '/payouts/' . $id);
                    return 'Submitted for approval.';
                case 'approve':
                    Auth::authorize('payouts.approve');
                    if ($p['status'] !== 'pending_approval') throw ValidationException::one('action', 'Only submitted payouts can be approved.');
                    if ((int) $p['created_by'] === Auth::id() && !Auth::isSuper()) throw ValidationException::one('action', 'A different user must approve this payout (maker-checker).');
                    DB::update('payouts', ['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
                    return 'Payout approved.';
                case 'pay':
                    Auth::authorize('payouts.pay');
                    if ($p['status'] !== 'approved') throw ValidationException::one('action', 'Only approved payouts can be marked paid.');
                    $d = Validator::validate(Request::all(), ['paid_at' => 'required|date', 'payment_mode' => 'required|in:neft,rtgs,imps,upi,cheque,cash,other', 'payment_reference' => 'required|len:100']);
                    if ($d['paid_at'] > date('Y-m-d')) throw ValidationException::one('paid_at', 'Payment date cannot be in the future.');
                    if (DB::value('SELECT COUNT(*) FROM payouts WHERE party_type = ? AND payment_reference = ? AND id <> ?', [$p['party_type'], $d['payment_reference'], $id])) throw ValidationException::one('payment_reference', 'This payment reference is already used on another payout.');
                    $proof = ($f = Request::file('proof')) ? Files::store($f, 'payout-proofs') : null;
                    DB::update('payouts', $d + ['status' => 'paid', 'proof_file_id' => $proof], 'id = ?', [$id]);
                    DB::query('UPDATE payout_items SET active_key = NULL WHERE payout_id = ?', [$id]);
                    foreach (DB::column('SELECT commission_id FROM payout_items WHERE payout_id = ?', [$id]) as $cid) {
                        $c = DB::find('commissions', (int) $cid);
                        DB::update('commissions', ['status' => M::isZero(CommissionService::outstanding($c)) ? 'paid' : 'approved'], 'id = ?', [$cid]);
                    }
                    $this->notifyParty($p, 'Payout ' . $p['payout_no'] . ' paid', M::format($p['net_amount']) . ' · ref ' . $d['payment_reference']);
                    return 'Payment recorded.';
                case 'cancel':
                    Auth::authorize('payouts.cancel');
                    if ($p['status'] === 'paid' || $p['status'] === 'cancelled') throw ValidationException::one('action', 'Paid or cancelled payouts cannot be cancelled. Use commission adjustments for corrections.');
                    $reason = Request::str('reason');
                    if ($reason === '') throw ValidationException::one('reason', 'Give a reason.');
                    foreach (DB::column('SELECT commission_id FROM payout_items WHERE payout_id = ?', [$id]) as $cid) DB::update('commissions', ['status' => 'approved'], 'id = ?', [$cid]);
                    DB::query('UPDATE payout_items SET active_key = NULL WHERE payout_id = ?', [$id]);
                    DB::update('payouts', ['status' => 'cancelled', 'cancel_reason' => $reason], 'id = ?', [$id]);
                    return 'Payout cancelled; commissions released.';
                default:
                    throw ValidationException::one('action', 'Unknown action.');
            }
        });
        Audit::log('payout_' . $a, 'payouts', $id, null, array_intersect_key(Request::all(), array_flip(['payment_reference', 'paid_at', 'payment_mode', 'reason'])));
        Response::success($msg, '/payouts/' . $id);
    }

    private function notifyParty(array $p, string $title, string $body): void
    {
        $col = ['dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id'][$p['party_type']] ?? null;
        if ($col) { $u = DB::column("SELECT id FROM users WHERE {$col} = ? AND status = 'active'", [$p['party_id']]); if ($u) Notifier::send($u, 'payout', $title, $body, '/partner/payouts'); }
        if (in_array($p['party_type'], ['employee', 'team_leader'], true) && ($u = Notifier::userForEmployee((int) $p['party_id']))) Notifier::send($u, 'payout', $title, $body, '/me');
    }

    public static function statementPdf(array $p): string
    {
        $items = DB::all('SELECT pi.*, c.commission_no, c.disbursement_date, c.base_amount, la.application_no, cu.name AS customer FROM payout_items pi JOIN commissions c ON c.id = pi.commission_id JOIN loan_applications la ON la.id = c.loan_application_id JOIN customers cu ON cu.id = la.customer_id WHERE pi.payout_id = ?', [$p['id']]);
        $h = '<h1>Payout statement ' . e($p['payout_no']) . '</h1><p class="meta">' . e($p['party_name']) . ' · Period ' . e(fmt_date($p['period_from']) . ' – ' . fmt_date($p['period_to'])) . ' · Status: ' . e(humanize($p['status'])) . ($p['payment_reference'] ? ' · Paid ' . e(fmt_date($p['paid_at'])) . ' ref ' . e($p['payment_reference']) : '') . '</p>'
            . '<table><thead><tr><th>Commission</th><th>Application</th><th>Customer</th><th>Disbursed on</th><th class="right">Loan amount</th><th class="right">Gross</th><th class="right">TDS</th><th class="right">Adj.</th><th class="right">Net</th></tr></thead><tbody>';
        foreach ($items as $i) $h .= '<tr><td>' . e($i['commission_no']) . '</td><td>' . e($i['application_no']) . '</td><td>' . e($i['customer']) . '</td><td>' . e(fmt_date($i['disbursement_date'])) . '</td><td class="right">' . e(M::format($i['base_amount'])) . '</td><td class="right">' . e(M::format($i['gross_amount'])) . '</td><td class="right">' . e(M::format($i['tds_amount'])) . '</td><td class="right">' . e(M::format($i['adjustments'])) . '</td><td class="right">' . e(M::format($i['net_amount'])) . '</td></tr>';
        $h .= '<tr class="total"><td colspan="5">Total</td><td class="right">' . e(M::format($p['gross_amount'])) . '</td><td class="right">' . e(M::format($p['tds_amount'])) . '</td><td class="right">' . e(M::format($p['adjustments'])) . '</td><td class="right">' . e(M::format($p['net_amount'])) . '</td></tr></tbody></table>';
        return Pdf::render($h, 'landscape');
    }

    public function statement(int $id): void
    {
        $p = $this->find($id);
        Response::stream(self::statementPdf($p), 'payout-' . $p['payout_no'] . '.pdf', 'application/pdf');
    }

    public function proof(int $id): void
    {
        $p = $this->find($id);
        if (!$p['proof_file_id']) throw new HttpException(404);
        Audit::log('document_view', 'payouts', $id);
        Files::serve((int) $p['proof_file_id']);
    }
}
