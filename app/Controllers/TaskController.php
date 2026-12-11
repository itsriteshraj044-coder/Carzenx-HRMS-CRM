<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

final class TaskController extends Controller
{
    private const STATUSES = ['todo' => 'To do', 'in_progress' => 'In progress', 'review' => 'In review', 'done' => 'Done', 'cancelled' => 'Cancelled'];
    private const RELATED = ['lead' => ['leads', 'lead_code', '/leads/'], 'loan_application' => ['loan_applications', 'application_no', '/loans/'], 'customer' => ['customers', 'customer_code', '/customers/'], 'employee' => ['employees', 'employee_code', '/employees/'], 'dealer' => ['dealers', 'dealer_code', '/dealers/'], 'dsa' => ['dsa_partners', 'dsa_code', '/dsa-partners/']];

    /** Visibility: company scope sees all; branch scope sees branch tasks; everyone sees tasks they own/participate in. */
    private function visible(string $a = 't'): array
    {
        $uid = (int) Auth::id();
        $base = "({$a}.assigned_to = ? OR {$a}.created_by = ? OR {$a}.id IN (SELECT task_id FROM task_participants WHERE user_id = ?))";
        $p = [$uid, $uid, $uid];
        if (Auth::scope() === 'company') return ['1=1', []];
        if (Auth::scope() === 'branch' && Auth::branchIds()) return ["({$base} OR {$a}.branch_id IN (" . DB::in(Auth::branchIds()) . '))', [...$p, ...Auth::branchIds()]];
        if (Auth::scope() === 'team') { $team = Scope::teamUserIds(); return ["({$base} OR {$a}.assigned_to IN (" . DB::in($team) . '))', [...$p, ...$team]]; }
        return [$base, $p];
    }

    private function find(int $id): array
    {
        [$w, $p] = $this->visible();
        return DB::one("SELECT t.*, u.name AS assignee, c.name AS creator FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN users c ON c.id = t.created_by WHERE t.id = ? AND t.deleted_at IS NULL AND {$w}", [$id, ...$p]) ?? throw new HttpException(404);
    }

    public function index(): void
    {
        [$w, $p] = $this->visible();
        $where = "t.deleted_at IS NULL AND t.parent_id IS NULL AND {$w}";
        if (Request::str('mine') === '1') { $where .= ' AND (t.assigned_to = ? OR t.id IN (SELECT task_id FROM task_participants WHERE user_id = ?))'; array_push($p, Auth::id(), Auth::id()); }
        if (Request::str('status') !== '') { $where .= ' AND t.status = ?'; $p[] = Request::str('status'); } elseif (Request::str('view') !== 'board') $where .= " AND t.status NOT IN ('done','cancelled')";
        if (Request::str('priority') !== '') { $where .= ' AND t.priority = ?'; $p[] = Request::str('priority'); }
        if (Request::str('overdue') === '1') $where .= " AND t.due_at < NOW() AND t.status NOT IN ('done','cancelled')";
        if (Request::int('assigned_to')) { $where .= ' AND t.assigned_to = ?'; $p[] = Request::int('assigned_to'); }
        if (($q = Request::str('q')) !== '') { $where .= ' AND (t.title LIKE ? OR t.task_no LIKE ?)'; array_push($p, $this->like($q), $this->like($q)); }
        $view = Request::str('view', 'list');
        $filters = $this->search('Task title or number') . $this->select('priority', ['urgent' => 'Urgent', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'], 'Any priority') . $this->select('assigned_to', Scope::assignableUsers(), 'Anyone') . '<input type="hidden" name="view" value="' . e($view) . '">';
        $actions = btn_link('List', '/tasks', 'list', $view === 'list' ? 'btn-primary' : 'btn-secondary') . btn_link('Board', '/tasks?view=board', 'kanban', $view === 'board' ? 'btn-primary' : 'btn-secondary') . btn_link('Calendar', '/tasks?view=calendar', 'calendar-days', $view === 'calendar' ? 'btn-primary' : 'btn-secondary')
            . (can('tasks.create') ? btn_link('New task', '/tasks/create', 'plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'New task']) : '');
        $quick = '<div class="mb-4 flex flex-wrap gap-2">' . implode('', array_map(fn($x) => '<a class="chip ' . (Request::str($x[1]) === $x[2] ? 'active' : '') . '" href="' . e(url('/tasks', [$x[1] => $x[2], 'view' => $view])) . '">' . $x[0] . '</a>', [['My tasks', 'mine', '1'], ['Overdue', 'overdue', '1'], ['Done', 'status', 'done']])) . '</div>';
        if ($view === 'board') {
            $rows = DB::all("SELECT t.*, u.name AS assignee FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE {$where} ORDER BY t.due_at IS NULL, t.due_at LIMIT 500", $p);
            $by = [];
            foreach ($rows as $r) $by[$r['status']][] = $r;
            $h = '<div class="flex gap-3 overflow-x-auto pb-4" data-kanban>';
            foreach (array_slice(self::STATUSES, 0, 4, true) as $s => $label) {
                $h .= '<div class="kanban-col" data-stage-id="' . $s . '" data-stage-name="' . e($label) . '" data-requires-remarks="0"><div class="flex items-center justify-between px-3 py-2.5"><span class="text-sm font-semibold">' . e($label) . '</span><span class="badge badge-gray" data-col-count>' . count($by[$s] ?? []) . '</span></div><div class="flex min-h-[5rem] flex-col gap-2 px-2 pb-2" data-col-cards>';
                foreach ($by[$s] ?? [] as $t) $h .= '<div class="kanban-card" draggable="true" data-move-url="' . e(url('/tasks/' . $t['id'] . '/status')) . '"><a class="text-sm font-semibold hover:underline" href="' . e(url('/tasks/' . $t['id'])) . '">' . e($t['title']) . '</a><div class="mt-1 flex items-center justify-between text-xs"><span class="text-ink-500">' . e($t['assignee'] ?? '—') . '</span>' . priority_badge($t['priority']) . '</div>'
                    . ($t['due_at'] ? '<div class="mt-1 text-xs ' . ($t['due_at'] < now() && $t['status'] !== 'done' ? 'font-semibold text-red-600' : 'text-ink-500') . '">Due ' . e(fmt_datetime($t['due_at'])) . '</div>' : '') . '<select class="input mt-2 py-1 text-xs lg:hidden" data-move-to aria-label="Move to"><option value="">Move to…</option>' . options(array_diff_key(array_slice(self::STATUSES, 0, 4, true), [$s => 1])) . '</select></div>';
                $h .= '</div></div>';
            }
            View::show('generic/list', ['title' => 'Tasks', 'actions' => $actions, 'before' => $quick . '<form class="card mb-4 flex flex-col gap-2 p-3 sm:flex-row sm:flex-wrap">' . $filters . '<button class="btn-secondary">Apply</button></form>' . $h . '</div>', 'body' => '', 'crumbs' => ['Tasks' => null]]);
        }
        if ($view === 'calendar') {
            $month = Request::str('month', date('Y-m'));
            if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
            $start = $month . '-01';
            $end = date('Y-m-t', strtotime($start));
            $rows = DB::all("SELECT t.* FROM tasks t WHERE t.deleted_at IS NULL AND {$w} AND t.due_at BETWEEN ? AND ? ORDER BY t.due_at", [...$this->visible()[1], $start, $end . ' 23:59:59']);
            $by = [];
            foreach ($rows as $r) $by[substr($r['due_at'], 0, 10)][] = $r;
            $h = '<div class="card-body"><div class="mb-3 flex items-center justify-between"><a class="btn-ghost btn-sm" href="?view=calendar&month=' . e(date('Y-m', strtotime($start . ' -1 month'))) . '">' . icon('chevron-left') . '</a><h2 class="font-semibold">' . e(date('F Y', strtotime($start))) . '</h2><a class="btn-ghost btn-sm" href="?view=calendar&month=' . e(date('Y-m', strtotime($start . ' +1 month'))) . '">' . icon('chevron-right') . '</a></div><div class="cal-grid">' . str_repeat('<div></div>', (int) date('w', strtotime($start)));
            for ($ts = strtotime($start); $ts <= strtotime($end); $ts += 86400) {
                $d = date('Y-m-d', $ts);
                $h .= '<div class="cal-cell"><div class="font-semibold">' . date('j', $ts) . '</div>';
                foreach (array_slice($by[$d] ?? [], 0, 3) as $t) $h .= '<a href="' . e(url('/tasks/' . $t['id'])) . '" class="mt-0.5 block truncate rounded bg-brand-100 px-1 text-brand-800 dark:bg-brand-500/20 dark:text-brand-200 ' . ($t['status'] === 'done' ? 'line-through opacity-60' : '') . '">' . e($t['title']) . '</a>';
                $h .= '</div>';
            }
            $this->list('Tasks', $h . '</div></div>', ['actions' => $actions, 'crumbs' => ['Tasks' => null]]);
        }
        [$rows, $total, $page, $per] = $this->paginate('SELECT t.*, u.name AS assignee, (SELECT COUNT(*) FROM task_checklist_items ci WHERE ci.task_id = t.id) items, (SELECT COUNT(*) FROM task_checklist_items ci WHERE ci.task_id = t.id AND ci.is_done = 1) done_items', "FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE {$where}", $p, 't.due_at IS NULL, t.due_at ASC, t.id DESC');
        $body = data_table($rows, [
            't' => ['Task', fn($t) => '<span class="font-semibold">' . e($t['title']) . '</span><div class="text-xs text-ink-500">' . e($t['task_no']) . ($t['category'] ? ' · ' . e($t['category']) : '') . ($t['items'] ? ' · ' . (int) $t['done_items'] . '/' . (int) $t['items'] . ' checklist' : '') . '</div>'],
            'a' => ['Assignee', fn($t) => e($t['assignee'] ?? '—')], 'p' => ['Priority', fn($t) => priority_badge($t['priority'])],
            'd' => ['Due', fn($t) => $t['due_at'] ? '<span class="' . ($t['due_at'] < now() && !in_array($t['status'], ['done', 'cancelled'], true) ? 'font-semibold text-red-600' : '') . '">' . e(fmt_datetime($t['due_at'])) . '</span>' : '—'],
            's' => ['Status', fn($t) => badge($t['status'], self::STATUSES[$t['status']])],
        ], fn($t) => '/tasks/' . $t['id'], 'tasks', empty_state('No tasks here', 'Create tasks and link them to leads, applications or customers.', 'list-checks')) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('Tasks', $body, ['actions' => $actions, 'before' => $quick, 'filters' => $filters, 'crumbs' => ['Tasks' => null]]);
    }

    private function fields(): array
    {
        return [
            'title' => ['label' => 'Title', 'required' => true, 'col' => 'full'],
            'description' => ['label' => 'Description', 'type' => 'textarea'],
            'assigned_to' => ['label' => 'Assign to', 'type' => 'select', 'required' => true],
            'participants' => ['type' => 'html', 'html' => ''],
            'priority' => ['label' => 'Priority', 'type' => 'select', 'required' => true, 'options' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'], 'default' => 'medium'],
            'category' => ['label' => 'Category'],
            'due_at' => ['label' => 'Due', 'type' => 'datetime'],
            'reminder_at' => ['label' => 'Remind at', 'type' => 'datetime'],
            'related_type' => ['label' => 'Linked to', 'type' => 'select', 'options' => ['lead' => 'Lead', 'loan_application' => 'Loan application', 'customer' => 'Customer', 'employee' => 'Employee', 'dealer' => 'Dealer', 'dsa' => 'DSA partner']],
            'related_ref' => ['label' => 'Linked record ID / number', 'help' => 'e.g. LD-2512-00012, LA-2025-26-00003, CUS-000010, DLR-0004'],
        ];
    }

    private function participantsHtml(array $selected = []): string
    {
        $h = '<span class="label">Participants</span><div class="max-h-40 space-y-1 overflow-y-auto rounded-lg border border-ink-200 p-2 dark:border-ink-700">';
        foreach (Scope::assignableUsers() as $id => $name) $h .= '<label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" name="participants[]" value="' . (int) $id . '"' . checked(in_array((int) $id, $selected, true)) . '>' . e($name) . '</label>';
        return $h . '</div>';
    }

    public function create(): void
    {
        $f = $this->fields();
        $f['participants']['html'] = $this->participantsHtml();
        $v = ['assigned_to' => Auth::id(), 'related_type' => Request::str('related_type') ?: null, 'related_ref' => Request::str('related_ref') ?: null];
        $this->form('New task', '/tasks', $f, $v, ['optionsMap' => ['assigned_to' => Scope::assignableUsers() + [Auth::id() => Auth::name()]], 'submit' => 'Create task', 'back' => '/tasks', 'hidden' => Request::int('parent_id') ? ['parent_id' => Request::int('parent_id')] : []]);
    }

    private function validated(): array
    {
        $d = Validator::validate(Request::all(), ['title' => 'required|len:190', 'description' => 'nullable|len:5000', 'assigned_to' => 'required|int', 'priority' => 'required|in:low,medium,high,urgent', 'category' => 'nullable|len:60', 'due_at' => 'nullable|datetime', 'reminder_at' => 'nullable|datetime',
            'related_type' => 'nullable|in:' . implode(',', array_keys(self::RELATED)), 'related_ref' => 'nullable|len:40', 'parent_id' => 'nullable|int']);
        $users = Scope::assignableUsers() + [Auth::id() => Auth::name()];
        if (!isset($users[(int) $d['assigned_to']])) throw ValidationException::one('assigned_to', 'Select a user in your scope.');
        $d['related_id'] = null;
        if ($d['related_type'] && $d['related_ref']) {
            [$table, $codeCol] = self::RELATED[$d['related_type']];
            $rid = DB::value('SELECT id FROM ' . $table . ' WHERE (' . $codeCol . ' = ? OR id = ?) AND deleted_at IS NULL', [$d['related_ref'], ctype_digit($d['related_ref']) ? (int) $d['related_ref'] : 0]);
            if (!$rid) throw ValidationException::one('related_ref', 'No matching record found.');
            $d['related_id'] = (int) $rid;
        } elseif ($d['related_type']) $d['related_type'] = null;
        unset($d['related_ref']);
        return $d;
    }

    public function store(): void
    {
        $d = $this->validated();
        if ($d['parent_id']) $this->find((int) $d['parent_id']);
        $id = DB::transaction(function () use ($d) {
            $id = DB::insert('tasks', $d + ['task_no' => Numbering::next('task'), 'status' => 'todo', 'branch_id' => Auth::user()['branch_id'], 'created_by' => Auth::id()]);
            foreach (array_unique(array_map('intval', Request::arr('participants'))) as $u) DB::query('INSERT IGNORE INTO task_participants (task_id, user_id) VALUES (?, ?)', [$id, $u]);
            DB::insert('task_comments', ['task_id' => $id, 'user_id' => Auth::id(), 'body' => 'Task created', 'is_system' => 1, 'created_at' => date('Y-m-d H:i:s')]);
            $notify = array_unique(array_filter([(int) $d['assigned_to'], ...array_map('intval', Request::arr('participants'))], fn($u) => $u !== Auth::id()));
            if ($notify) Notifier::send($notify, 'task', 'Task assigned: ' . $d['title'], $d['due_at'] ? 'Due ' . fmt_datetime($d['due_at']) : '', '/tasks/' . $id);
            Audit::log('create', 'tasks', $id);
            return $id;
        });
        Response::success('Task created.', '/tasks/' . $id);
    }

    public function show(int $id): void
    {
        $t = $this->find($id);
        $related = null;
        if ($t['related_type'] && isset(self::RELATED[$t['related_type']])) {
            [$table, $col, $path] = self::RELATED[$t['related_type']];
            $related = ['label' => DB::value("SELECT {$col} FROM {$table} WHERE id = ?", [$t['related_id']]), 'url' => $path . $t['related_id']];
        }
        View::show('tasks/show', ['title' => $t['title'], 't' => $t, 'related' => $related, 'statuses' => self::STATUSES,
            'participants' => DB::all('SELECT u.id, u.name FROM task_participants tp JOIN users u ON u.id = tp.user_id WHERE tp.task_id = ?', [$id]),
            'checklist' => DB::all('SELECT * FROM task_checklist_items WHERE task_id = ? ORDER BY sort_order, id', [$id]),
            'subtasks' => DB::all('SELECT t.*, u.name AS assignee FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.parent_id = ? AND t.deleted_at IS NULL', [$id]),
            'comments' => DB::all('SELECT c.*, u.name FROM task_comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.task_id = ? ORDER BY c.id', [$id]),
            'attachments' => DB::all('SELECT a.*, f.original_name, f.size FROM task_attachments a JOIN files f ON f.id = a.file_id WHERE a.task_id = ?', [$id]),
            'crumbs' => ['Tasks' => '/tasks', $t['task_no'] => null]]);
    }

    public function edit(int $id): void
    {
        $t = $this->find($id);
        $f = $this->fields();
        $f['participants']['html'] = $this->participantsHtml(array_map('intval', DB::column('SELECT user_id FROM task_participants WHERE task_id = ?', [$id])));
        if ($t['related_type']) $t['related_ref'] = DB::value('SELECT ' . self::RELATED[$t['related_type']][1] . ' FROM ' . self::RELATED[$t['related_type']][0] . ' WHERE id = ?', [$t['related_id']]);
        $this->form('Edit task', '/tasks/' . $id, $f, $t, ['optionsMap' => ['assigned_to' => Scope::assignableUsers() + [Auth::id() => Auth::name()]], 'submit' => 'Save', 'back' => '/tasks/' . $id]);
    }

    public function update(int $id): void
    {
        $t = $this->find($id);
        $d = $this->validated();
        unset($d['parent_id']);
        DB::transaction(function () use ($t, $d, $id) {
            DB::update('tasks', $d, 'id = ?', [$id]);
            DB::query('DELETE FROM task_participants WHERE task_id = ?', [$id]);
            foreach (array_unique(array_map('intval', Request::arr('participants'))) as $u) DB::query('INSERT IGNORE INTO task_participants (task_id, user_id) VALUES (?, ?)', [$id, $u]);
            if ((int) $t['assigned_to'] !== (int) $d['assigned_to']) {
                DB::insert('task_comments', ['task_id' => $id, 'user_id' => Auth::id(), 'body' => 'Reassigned to ' . DB::value('SELECT name FROM users WHERE id = ?', [$d['assigned_to']]), 'is_system' => 1, 'created_at' => date('Y-m-d H:i:s')]);
                if ((int) $d['assigned_to'] !== Auth::id()) Notifier::send((int) $d['assigned_to'], 'task', 'Task assigned: ' . $d['title'], '', '/tasks/' . $id);
            }
            Audit::log('update', 'tasks', $id, $t, $d);
        });
        Response::success('Task updated.', '/tasks/' . $id);
    }

    public function status(int $id): void
    {
        $t = $this->find($id);
        $s = Request::str('status') ?: Request::str('stage_id');
        if (!isset(self::STATUSES[$s])) throw ValidationException::one('status', 'Invalid status.');
        if ($s === 'done' && DB::value('SELECT COUNT(*) FROM tasks WHERE parent_id = ? AND deleted_at IS NULL AND status NOT IN (\'done\',\'cancelled\')', [$id])) throw ValidationException::one('status', 'Complete or cancel the subtasks first.');
        DB::update('tasks', ['status' => $s, 'completed_at' => $s === 'done' ? date('Y-m-d H:i:s') : null], 'id = ?', [$id]);
        DB::insert('task_comments', ['task_id' => $id, 'user_id' => Auth::id(), 'body' => 'Status changed to ' . self::STATUSES[$s], 'is_system' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        if ($s === 'done' && (int) $t['created_by'] !== Auth::id() && $t['created_by']) Notifier::send((int) $t['created_by'], 'task', 'Task completed: ' . $t['title'], '', '/tasks/' . $id);
        Response::success('Status updated to ' . self::STATUSES[$s] . '.', '/tasks/' . $id);
    }

    public function comment(int $id): void
    {
        $t = $this->find($id);
        $b = Request::str('body');
        if ($b === '' || mb_strlen($b) > 5000) throw ValidationException::one('body', 'Enter a comment.');
        DB::insert('task_comments', ['task_id' => $id, 'user_id' => Auth::id(), 'body' => $b, 'created_at' => date('Y-m-d H:i:s')]);
        $notify = array_unique(array_filter([(int) $t['assigned_to'], (int) $t['created_by'], ...array_map('intval', DB::column('SELECT user_id FROM task_participants WHERE task_id = ?', [$id]))], fn($u) => $u && $u !== Auth::id()));
        if ($notify) Notifier::send($notify, 'task', 'New comment on ' . $t['task_no'], str_limit($b, 120), '/tasks/' . $id);
        Response::success('Comment added.', '/tasks/' . $id);
    }

    public function addChecklist(int $id): void
    {
        $this->find($id);
        $title = Request::str('title');
        if ($title === '' || mb_strlen($title) > 190) throw ValidationException::one('title', 'Enter an item.');
        DB::insert('task_checklist_items', ['task_id' => $id, 'title' => $title, 'sort_order' => (int) DB::value('SELECT COUNT(*) FROM task_checklist_items WHERE task_id = ?', [$id])]);
        Response::success('Item added.', '/tasks/' . $id);
    }

    public function toggleChecklist(int $itemId): void
    {
        $i = DB::find('task_checklist_items', $itemId) ?? throw new HttpException(404);
        $this->find((int) $i['task_id']);
        $done = $i['is_done'] ? 0 : 1;
        DB::update('task_checklist_items', ['is_done' => $done, 'done_by' => $done ? Auth::id() : null, 'done_at' => $done ? date('Y-m-d H:i:s') : null], 'id = ?', [$itemId]);
        Response::success($done ? 'Item completed.' : 'Item reopened.', '/tasks/' . $i['task_id']);
    }

    public function attach(int $id): void
    {
        $this->find($id);
        $f = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        DB::insert('task_attachments', ['task_id' => $id, 'file_id' => Files::store($f, 'task-files', ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'csv', 'doc', 'docx']), 'uploaded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
        Response::success('File attached.', '/tasks/' . $id);
    }

    public function attachment(int $id): void
    {
        $a = DB::find('task_attachments', $id) ?? throw new HttpException(404);
        $this->find((int) $a['task_id']);
        Files::serve((int) $a['file_id']);
    }

    public function destroy(int $id): void
    {
        $t = $this->find($id);
        DB::update('tasks', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ? OR parent_id = ?', [$id, $id]);
        Audit::log('delete', 'tasks', $id, $t, null);
        Response::success('Task deleted.', '/tasks');
    }
}
