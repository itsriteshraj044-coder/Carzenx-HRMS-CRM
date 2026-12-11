<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\LeadService;

final class FollowUpController extends Controller
{
    private const SCOPE = ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']];
    private const OUTCOMES = ['connected' => 'Connected', 'not_reachable' => 'Not reachable', 'busy' => 'Busy', 'switched_off' => 'Switched off', 'callback_requested' => 'Call back requested', 'interested' => 'Interested', 'not_interested' => 'Not interested', 'wrong_number' => 'Wrong number', 'meeting_done' => 'Meeting done', 'other' => 'Other'];
    private const TYPES = ['call' => 'Call', 'meeting' => 'Meeting', 'whatsapp' => 'WhatsApp', 'email' => 'Email', 'visit' => 'Visit'];

    public static function schedule(string $type, int $relatedId, string $when, int $userId, string $channel, ?string $purpose, ?int $branchId, string $priority = 'medium'): int
    {
        $id = DB::insert('follow_ups', ['related_type' => $type, 'related_id' => $relatedId, 'branch_id' => $branchId, 'type' => $channel, 'scheduled_at' => $when, 'assigned_to' => $userId, 'priority' => $priority, 'purpose' => $purpose, 'status' => 'pending', 'created_by' => Auth::id()]);
        if ($type === 'lead') {
            DB::query("UPDATE leads SET next_follow_up_at = (SELECT MIN(scheduled_at) FROM follow_ups WHERE related_type = 'lead' AND related_id = ? AND status = 'pending') WHERE id = ?", [$relatedId, $relatedId]);
            LeadService::activity($relatedId, 'followup', ucfirst($channel) . ' follow-up scheduled for ' . fmt_datetime($when), $purpose);
        }
        if ($userId !== Auth::id()) Notifier::send($userId, 'followup_due', 'Follow-up scheduled', fmt_datetime($when) . ($purpose ? ' · ' . $purpose : ''), '/follow-ups');
        return $id;
    }

    private function relatedLabelSql(): string
    {
        return "CASE f.related_type WHEN 'lead' THEN (SELECT CONCAT(name, '|', mobile, '|', lead_code) FROM leads WHERE id = f.related_id)
            WHEN 'customer' THEN (SELECT CONCAT(name, '|', mobile, '|', customer_code) FROM customers WHERE id = f.related_id)
            WHEN 'loan_application' THEN (SELECT CONCAT(c.name, '|', c.mobile, '|', la.application_no) FROM loan_applications la JOIN customers c ON c.id = la.customer_id WHERE la.id = f.related_id)
            WHEN 'dsa' THEN (SELECT CONCAT(name, '|', mobile, '|', dsa_code) FROM dsa_partners WHERE id = f.related_id)
            WHEN 'dealer' THEN (SELECT CONCAT(showroom_name, '|', mobile, '|', dealer_code) FROM dealers WHERE id = f.related_id) END AS related_label";
    }

    private function relatedUrl(array $f): string
    {
        return match ($f['related_type']) { 'lead' => '/leads/', 'customer' => '/customers/', 'loan_application' => '/loans/', 'dsa' => '/dsa-partners/', default => '/dealers/' } . $f['related_id'] . ($f['related_type'] === 'customer' ? '/360' : '');
    }

    public function index(): void
    {
        [$w, $p] = Scope::where('f', self::SCOPE);
        $tab = Request::str('tab', 'today');
        $cond = match ($tab) {
            'overdue' => "f.status = 'pending' AND f.scheduled_at < NOW()",
            'upcoming' => "f.status = 'pending' AND f.scheduled_at > ?",
            'completed' => "f.status = 'completed'",
            'all' => '1=1',
            default => "f.status = 'pending' AND f.scheduled_at BETWEEN ? AND ?",
        };
        $params = $p;
        if ($tab === 'upcoming') $params[] = date('Y-m-d 23:59:59');
        if (!in_array($tab, ['overdue', 'upcoming', 'completed', 'all'], true)) array_push($params, date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59'));
        if (Request::str('mine') === '1') { $cond .= ' AND f.assigned_to = ?'; $params[] = Auth::id(); }
        if (Request::int('assigned_to')) { $cond .= ' AND f.assigned_to = ?'; $params[] = Request::int('assigned_to'); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT f.*, u.name AS owner, ' . $this->relatedLabelSql(), "FROM follow_ups f LEFT JOIN users u ON u.id = f.assigned_to WHERE {$w} AND {$cond}", $params, $tab === 'completed' ? 'f.completed_at DESC' : 'f.scheduled_at ASC');
        $counts = DB::one("SELECT SUM(f.status = 'pending' AND f.scheduled_at < NOW()) overdue, SUM(f.status = 'pending' AND DATE(f.scheduled_at) = CURDATE()) today, SUM(f.status = 'completed' AND DATE(f.completed_at) = CURDATE()) done FROM follow_ups f WHERE {$w}", $p);
        $body = data_table($rows, [
            'when' => ['When', fn($f) => '<span class="font-semibold ' . ($f['status'] === 'pending' && $f['scheduled_at'] < now() ? 'text-red-600' : '') . '">' . e(fmt_datetime($f['scheduled_at'])) . '</span><div class="text-xs text-ink-500">' . e(self::TYPES[$f['type']]) . ' · ' . e(humanize($f['priority'])) . '</div>'],
            'who' => ['Customer', function ($f) { [$n, $m, $code] = array_pad(explode('|', (string) $f['related_label']), 3, ''); return '<a class="font-medium hover:underline" href="' . e(url($this->relatedUrl($f))) . '">' . e($n ?: '—') . '</a><div class="text-xs text-ink-500">' . e($code) . '</div>'; }],
            'contact' => ['Contact', function ($f) { $m = explode('|', (string) $f['related_label'])[1] ?? ''; return $m ? '<div class="flex gap-2"><a class="btn-secondary btn-sm" href="' . e(tel_link($m)) . '">' . icon('phone') . '</a><a class="btn-secondary btn-sm" target="_blank" rel="noopener" href="' . e(whatsapp_link($m)) . '">' . icon('message-circle', 'h-4 w-4 text-emerald-600') . '</a></div>' : '—'; }],
            'purpose' => ['Purpose / notes', fn($f) => e(str_limit($f['purpose'] ?? '', 60)) . ($f['outcome'] ? '<div class="text-xs">' . badge('info', self::OUTCOMES[$f['outcome']]) . ' ' . e(str_limit($f['notes'] ?? '', 60)) . '</div>' : '')],
            'owner' => ['Owner', fn($f) => e($f['owner'] ?? '')],
            'act' => ['', fn($f) => $f['status'] === 'pending' && can('followups.edit') ? '<div class="flex justify-end gap-1">' . btn_link('Complete', '/follow-ups/create?complete=' . $f['id'], 'check', 'btn-success btn-sm', ['data-slideover' => '', 'data-title' => 'Complete follow-up'])
                . post_button('Cancel', '/follow-ups/' . $f['id'] . '/cancel', 'btn-ghost btn-sm', '', ['ajax' => true, 'confirm' => 'Cancel this follow-up?']) . '</div>' : badge($f['status'])],
        ], null, 'fu', empty_state(match ($tab) { 'overdue' => 'No overdue follow-ups', 'upcoming' => 'Nothing scheduled ahead', default => 'Nothing due today' }, 'Great work — you are on top of your pipeline.', 'phone-call')) . ($rows ? pagination($total, $page, $per) : '');
        $kpis = '<div class="mb-5 grid grid-cols-3 gap-3">' . kpi_card('Due today', (string) (int) $counts['today'], 'calendar-clock', 'brand', '', '/follow-ups') . kpi_card('Overdue', (string) (int) $counts['overdue'], 'alarm-clock', 'red', '', '/follow-ups?tab=overdue') . kpi_card('Completed today', (string) (int) $counts['done'], 'circle-check', 'green', '', '/follow-ups?tab=completed') . '</div>';
        $tabs = $this->tabLinks(['today' => ['Today', '/follow-ups'], 'overdue' => ['Overdue', '/follow-ups?tab=overdue'], 'upcoming' => ['Upcoming', '/follow-ups?tab=upcoming'], 'completed' => ['Completed', '/follow-ups?tab=completed'], 'all' => ['All', '/follow-ups?tab=all']], $tab);
        $this->list('Follow-ups', $body, ['tabs' => $tabs, 'before' => $kpis, 'actions' => btn_link('Calendar', '/follow-ups/calendar', 'calendar-days') . (can('followups.create') ? btn_link('Schedule', '/follow-ups/create', 'plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'Schedule follow-up']) : ''),
            'filters' => $this->select('assigned_to', Scope::assignableUsers(), 'Everyone') . '<input type="hidden" name="tab" value="' . e($tab) . '">', 'crumbs' => ['Follow-ups' => null]]);
    }

    public function calendar(): void
    {
        [$w, $p] = Scope::where('f', self::SCOPE);
        $month = Request::str('month', date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        $rows = DB::all('SELECT f.*, ' . $this->relatedLabelSql() . " FROM follow_ups f WHERE {$w} AND f.status IN ('pending','completed') AND f.scheduled_at BETWEEN ? AND ? ORDER BY f.scheduled_at", [...$p, $start, $end . ' 23:59:59']);
        $by = [];
        foreach ($rows as $r) $by[substr($r['scheduled_at'], 0, 10)][] = $r;
        $h = '<div class="card-body"><div class="mb-3 flex items-center justify-between"><a class="btn-ghost btn-sm" href="?month=' . e(date('Y-m', strtotime($start . ' -1 month'))) . '" aria-label="Previous">' . icon('chevron-left') . '</a><h2 class="font-semibold">' . e(date('F Y', strtotime($start))) . '</h2><a class="btn-ghost btn-sm" href="?month=' . e(date('Y-m', strtotime($start . ' +1 month'))) . '" aria-label="Next">' . icon('chevron-right') . '</a></div>'
            . '<div class="cal-grid mb-1 text-center text-[0.68rem] font-semibold uppercase text-ink-400"><div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div></div><div class="cal-grid">' . str_repeat('<div></div>', (int) date('w', strtotime($start)));
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $h .= '<div class="cal-cell ' . ($d === date('Y-m-d') ? 'ring-2 ring-brand-500' : '') . '"><div class="font-semibold">' . date('j', $ts) . '</div>';
            foreach (array_slice($by[$d] ?? [], 0, 3) as $f) {
                $n = explode('|', (string) $f['related_label'])[0] ?? '';
                $h .= '<a href="' . e(url($this->relatedUrl($f))) . '" class="mt-0.5 block truncate rounded px-1 ' . ($f['status'] === 'completed' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200' : ($f['scheduled_at'] < now() ? 'bg-red-100 text-red-800 dark:bg-red-500/20 dark:text-red-200' : 'bg-brand-100 text-brand-800 dark:bg-brand-500/20 dark:text-brand-200')) . '">' . e(date('H:i', strtotime($f['scheduled_at'])) . ' ' . $n) . '</a>';
            }
            if (count($by[$d] ?? []) > 3) $h .= '<div class="text-ink-500">+' . (count($by[$d]) - 3) . '</div>';
            $h .= '</div>';
        }
        $h .= '</div></div>';
        $this->list('Follow-up calendar', $h, ['actions' => btn_link('List', '/follow-ups', 'list'), 'crumbs' => ['Follow-ups' => '/follow-ups', 'Calendar' => null]]);
    }

    public function create(): void
    {
        if ($cid = Request::int('complete')) {
            $f = DB::one('SELECT * FROM follow_ups WHERE id = ?', [$cid]) ?? throw new HttpException(404);
            Scope::assert('follow_ups', $cid, self::SCOPE);
            $this->form('Complete follow-up', '/follow-ups/' . $cid . '/complete', [
                'outcome' => ['label' => 'Outcome', 'type' => 'select', 'required' => true, 'options' => self::OUTCOMES, 'col' => 'full'],
                'notes' => ['label' => 'Notes', 'type' => 'textarea', 'required' => true],
                'next_at' => ['label' => 'Schedule next follow-up (optional)', 'type' => 'datetime'],
                'next_type' => ['label' => 'Next follow-up type', 'type' => 'select', 'options' => self::TYPES, 'default' => 'call'],
            ], [], ['submit' => 'Complete']);
        }
        $type = Request::str('related_type', 'lead');
        $rid = Request::int('related_id');
        $fields = [];
        $opts = ['assigned_to' => Scope::assignableUsers()];
        if (!$rid) {
            [$w, $p] = Scope::where('l', LeadService::SCOPE);
            $fields['related_id'] = ['label' => 'Lead', 'type' => 'select', 'required' => true, 'col' => 'full'];
            $opts['related_id'] = DB::pairs("SELECT l.id, CONCAT(l.name, ' · ', l.mobile, ' · ', l.lead_code) FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.deleted_at IS NULL AND ws.is_terminal = 0 AND {$w} ORDER BY l.id DESC LIMIT 500", $p);
            $type = 'lead';
        }
        $fields += [
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => self::TYPES, 'default' => 'call'],
            'scheduled_at' => ['label' => 'Date & time', 'type' => 'datetime', 'required' => true],
            'priority' => ['label' => 'Priority', 'type' => 'select', 'required' => true, 'options' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'], 'default' => 'medium'],
            'assigned_to' => ['label' => 'Assigned to', 'type' => 'select', 'required' => true],
            'purpose' => ['label' => 'Purpose', 'col' => 'full'],
        ];
        $this->form('Schedule follow-up', '/follow-ups', $fields, ['assigned_to' => Auth::id(), 'scheduled_at' => date('Y-m-d H:00:00', strtotime('+1 day 10:00'))], ['optionsMap' => $opts, 'hidden' => array_filter(['related_type' => $type, 'related_id' => $rid]), 'submit' => 'Schedule', 'back' => '/follow-ups']);
    }

    private function assertRelated(string $type, int $id): ?int
    {
        $row = match ($type) {
            'lead' => Scope::assert('leads', $id, LeadService::SCOPE),
            'customer' => Scope::assert('customers', $id, CustomerController::SCOPE),
            'loan_application' => Scope::assert('loan_applications', $id, \App\Services\LoanService::SCOPE),
            'dsa' => Scope::assert('dsa_partners', $id, ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']]),
            'dealer' => Scope::assert('dealers', $id, ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']]),
            default => throw ValidationException::one('related_type', 'Invalid record type.'),
        };
        return $row['branch_id'] ? (int) $row['branch_id'] : null;
    }

    public function store(): void
    {
        $d = Validator::validate(Request::all(), ['related_type' => 'required|in:lead,customer,loan_application,dsa,dealer', 'related_id' => 'required|int', 'type' => 'required|in:call,meeting,whatsapp,email,visit', 'scheduled_at' => 'required|datetime', 'priority' => 'required|in:low,medium,high,urgent', 'assigned_to' => 'required|int', 'purpose' => 'nullable|len:255']);
        if (!array_key_exists((int) $d['assigned_to'], Scope::assignableUsers()) && (int) $d['assigned_to'] !== Auth::id()) throw ValidationException::one('assigned_to', 'Select a user in your scope.');
        if (strtotime($d['scheduled_at']) < time() - 300) throw ValidationException::one('scheduled_at', 'Choose a future time.');
        $branch = $this->assertRelated($d['related_type'], (int) $d['related_id']);
        $id = self::schedule($d['related_type'], (int) $d['related_id'], $d['scheduled_at'], (int) $d['assigned_to'], $d['type'], $d['purpose'], $branch, $d['priority']);
        Audit::log('create', 'follow_ups', $id);
        Response::success('Follow-up scheduled for ' . fmt_datetime($d['scheduled_at']) . '.', '/follow-ups');
    }

    public function complete(int $id): void
    {
        $f = Scope::assert('follow_ups', $id, self::SCOPE);
        if ($f['status'] !== 'pending') throw ValidationException::one('outcome', 'This follow-up is already closed.');
        $d = Validator::validate(Request::all(), ['outcome' => 'required|in:' . implode(',', array_keys(self::OUTCOMES)), 'notes' => 'required|len:5000', 'next_at' => 'nullable|datetime', 'next_type' => 'nullable|in:call,meeting,whatsapp,email,visit']);
        DB::transaction(function () use ($f, $d, $id) {
            DB::update('follow_ups', ['status' => 'completed', 'outcome' => $d['outcome'], 'notes' => $d['notes'], 'completed_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            if ($f['related_type'] === 'lead') {
                LeadService::activity((int) $f['related_id'], $f['type'] === 'meeting' ? 'meeting' : 'call', 'Follow-up completed: ' . self::OUTCOMES[$d['outcome']], $d['notes']);
                $lead = DB::find('leads', (int) $f['related_id']);
                $cur = DB::find('workflow_stages', (int) $lead['stage_id']);
                if (in_array($cur['code'], ['new_lead', 'assigned'], true) && in_array($d['outcome'], ['connected', 'interested', 'not_interested', 'callback_requested', 'meeting_done'], true)) LeadService::changeStage($lead, (int) LeadService::stage('contacted')['id'], 'Auto: follow-up completed');
            }
            if ($d['next_at']) self::schedule($f['related_type'], (int) $f['related_id'], $d['next_at'], (int) $f['assigned_to'], $d['next_type'] ?: 'call', 'Next follow-up', $f['branch_id'] ? (int) $f['branch_id'] : null);
            elseif ($f['related_type'] === 'lead') DB::query("UPDATE leads SET next_follow_up_at = (SELECT MIN(scheduled_at) FROM follow_ups WHERE related_type = 'lead' AND related_id = ? AND status = 'pending') WHERE id = ?", [$f['related_id'], $f['related_id']]);
            Audit::log('complete', 'follow_ups', $id, null, $d);
        });
        Response::success('Follow-up completed.', '/follow-ups');
    }

    public function reschedule(int $id): void
    {
        $f = Scope::assert('follow_ups', $id, self::SCOPE);
        if ($f['status'] !== 'pending') throw ValidationException::one('scheduled_at', 'Only pending follow-ups can be rescheduled.');
        $d = Validator::validate(Request::all(), ['scheduled_at' => 'required|datetime', 'reason' => 'nullable|len:255']);
        DB::transaction(function () use ($f, $d, $id) {
            DB::update('follow_ups', ['status' => 'rescheduled', 'notes' => $d['reason']], 'id = ?', [$id]);
            $new = self::schedule($f['related_type'], (int) $f['related_id'], $d['scheduled_at'], (int) $f['assigned_to'], $f['type'], $f['purpose'], $f['branch_id'] ? (int) $f['branch_id'] : null, $f['priority']);
            DB::update('follow_ups', ['rescheduled_from_id' => $id], 'id = ?', [$new]);
        });
        Response::success('Rescheduled.', '/follow-ups');
    }

    public function cancel(int $id): void
    {
        $f = Scope::assert('follow_ups', $id, self::SCOPE);
        if ($f['status'] !== 'pending') throw ValidationException::one('_', 'Already closed.');
        DB::update('follow_ups', ['status' => 'cancelled'], 'id = ?', [$id]);
        if ($f['related_type'] === 'lead') DB::query("UPDATE leads SET next_follow_up_at = (SELECT MIN(scheduled_at) FROM follow_ups WHERE related_type = 'lead' AND related_id = ? AND status = 'pending') WHERE id = ?", [$f['related_id'], $f['related_id']]);
        Response::success('Follow-up cancelled.', '/follow-ups');
    }
}
