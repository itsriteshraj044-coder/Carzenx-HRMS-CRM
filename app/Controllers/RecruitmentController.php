<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\View;
use App\Resources\Candidates;
use App\Services\Pdf;

/** Recruitment pipeline board + HR letter generation (offer, appointment, experience, relieving, salary certificate). */
final class RecruitmentController extends Controller
{
    public function index(): void
    {
        $job = Request::int('job_id');
        $where = 'c.deleted_at IS NULL';
        $p = [];
        if ($job) { $where .= ' AND c.job_id = ?'; $p[] = $job; }
        $cands = DB::all("SELECT c.*, j.title AS job FROM candidates c LEFT JOIN recruitment_jobs j ON j.id = c.job_id WHERE {$where} ORDER BY c.updated_at DESC, c.id DESC LIMIT 500", $p);
        $by = [];
        foreach ($cands as $c) $by[$c['stage']][] = $c;
        $stats = DB::one("SELECT COUNT(*) total, SUM(stage = 'hired') hired, SUM(stage IN ('interview','shortlisted')) active, SUM(created_at >= ?) recent FROM candidates WHERE deleted_at IS NULL", [date('Y-m-01')]);
        $openJobs = (int) DB::value("SELECT COALESCE(SUM(openings),0) FROM recruitment_jobs WHERE status = 'open' AND deleted_at IS NULL");
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Open positions', (string) $openJobs, 'briefcase', 'brand', '', '/jobs?status=open') . kpi_card('Candidates', (string) (int) $stats['total'], 'users', 'violet', (int) $stats['recent'] . ' this month')
            . kpi_card('In interview / shortlisted', (string) (int) $stats['active'], 'calendar-clock', 'amber') . kpi_card('Hired', (string) (int) $stats['hired'], 'user-check', 'green') . '</div>';
        $board = '<div class="flex gap-3 overflow-x-auto pb-3" data-kanban>';
        foreach (Candidates::STAGES as $stage => $label) {
            $board .= '<div class="kanban-col" data-stage-id="' . e($stage) . '" data-stage-name="' . e($label) . '" data-requires-remarks="' . ($stage === 'rejected' ? '1' : '0') . '"><div class="flex items-center justify-between px-3 py-2.5"><span class="text-sm font-semibold">' . e($label) . '</span><span class="badge badge-gray" data-col-count>' . count($by[$stage] ?? []) . '</span></div><div class="flex min-h-[4rem] flex-col gap-2 px-2 pb-2" data-col-cards>';
            foreach ($by[$stage] ?? [] as $c) {
                $board .= '<div class="kanban-card" draggable="true" data-move-url="' . e(url('/candidates/' . $c['id'] . '/stage')) . '"><a class="block text-sm font-semibold hover:underline" href="' . e(url('/candidates/' . $c['id'])) . '">' . e($c['name']) . '</a><div class="text-xs text-ink-500">' . e($c['job'] ?? 'General') . '</div>'
                    . '<div class="mt-1 flex items-center justify-between text-xs text-ink-500"><span>' . e($c['experience_years'] !== null ? (float) $c['experience_years'] . ' yrs' : '') . '</span><span>' . ($c['rating'] ? str_repeat('★', (int) $c['rating']) : '') . '</span></div>'
                    . (can('recruitment.edit') ? '<select class="input mt-2 py-1 text-xs lg:hidden" data-move-to aria-label="Move to"><option value="">Move to…</option>' . options(array_diff_key(Candidates::STAGES, [$stage => 1])) . '</select>' : '') . '</div>';
            }
            $board .= '</div></div>';
        }
        $board .= '</div>';
        $actions = btn_link('Job openings', '/jobs', 'briefcase') . btn_link('Interviews', '/interviews', 'calendar-clock') . (can('recruitment.letters') ? btn_link('Letter templates', '/letter-templates', 'file-signature') : '') . (can('recruitment.create') ? btn_link('Add candidate', '/candidates/create', 'user-plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'Add candidate']) : '');
        $filters = '<form method="get" class="mb-4 flex gap-2"><select name="job_id" class="input sm:w-72" data-autosubmit aria-label="Job">' . options(DB::pairs('SELECT id, title FROM recruitment_jobs WHERE deleted_at IS NULL ORDER BY id DESC'), $job, 'All job openings') . '</select></form>';
        View::show('generic/list', ['title' => 'Recruitment', 'subtitle' => 'Drag candidates between stages (or use “Move to” on mobile).', 'actions' => $actions, 'before' => $kpis . $filters . $board, 'body' => '', 'crumbs' => ['Recruitment' => null]]);
    }

    public function stage(int $id): void
    {
        $c = DB::one('SELECT * FROM candidates WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $stage = Request::str('stage_id');
        if (!isset(Candidates::STAGES[$stage])) throw ValidationException::one('stage_id', 'Invalid stage.');
        if ($stage === 'hired' && !$c['employee_id']) throw ValidationException::one('stage_id', 'Use “Convert to employee” to hire a candidate.');
        $upd = ['stage' => $stage];
        if ($stage === 'rejected') $upd['rejection_reason'] = mb_substr(Request::str('remarks'), 0, 500) ?: 'Not specified';
        DB::update('candidates', $upd, 'id = ?', [$id]);
        Audit::log('stage', 'candidates', $id, ['stage' => $c['stage']], $upd);
        Response::json(['ok' => true, 'message' => 'Moved to ' . Candidates::STAGES[$stage] . '.']);
    }

    public function resume(int $id): void
    {
        $fid = DB::value('SELECT resume_file_id FROM candidates WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        Audit::log('document_access', 'candidates', $id, null, null, 'resume');
        Files::serve((int) $fid);
    }

    public function convertForm(int $id): void
    {
        $c = DB::one('SELECT * FROM candidates WHERE id = ?', [$id]) ?? throw new HttpException(404);
        if ($c['employee_id']) Response::redirect('/employees/' . $c['employee_id']);
        Response::redirect('/employees/create?candidate_id=' . $id);
    }

    private const TYPES = ['offer' => 'Offer letter', 'appointment' => 'Appointment letter', 'experience' => 'Experience letter', 'relieving' => 'Relieving letter', 'salary_certificate' => 'Salary certificate'];

    public function letterForm(): void
    {
        $emp = Request::int('employee_id');
        $cand = Request::int('candidate_id');
        $templates = DB::pairs("SELECT id, CONCAT(name, ' (', type, ')') FROM letter_templates WHERE is_active = 1" . ($cand ? " AND type = 'offer'" : " AND type <> 'offer'") . ' ORDER BY name');
        $this->form('Generate letter', '/letters/generate', [
            'template_id' => ['label' => 'Template', 'type' => 'select', 'required' => true, 'col' => 'full'],
            'letter_date' => ['label' => 'Letter date', 'type' => 'date', 'required' => true],
            'ctc' => ['label' => 'CTC override (₹/year, optional)', 'type' => 'money', 'help' => 'Defaults to the offered CTC / current salary structure.'],
        ], ['letter_date' => date('Y-m-d')], ['optionsMap' => ['template_id' => $templates], 'hidden' => array_filter(['employee_id' => $emp, 'candidate_id' => $cand]), 'submit' => 'Generate PDF']);
    }

    public function generateLetter(): void
    {
        $tpl = DB::one('SELECT * FROM letter_templates WHERE id = ? AND is_active = 1', [Request::int('template_id')]) ?? throw ValidationException::one('template_id', 'Select a template.');
        $date = Request::str('letter_date', date('Y-m-d'));
        if (!strtotime($date)) throw ValidationException::one('letter_date', 'Invalid date.');
        $vars = ['{{date}}' => fmt_date($date), '{{company_name}}' => (string) setting('company.name', 'Carzenx Pvt. Ltd.')];
        $empId = Request::int('employee_id') ?: null;
        $candId = Request::int('candidate_id') ?: null;
        $ctcOverride = Request::str('ctc');
        if ($empId) {
            $e = Scope::assert('employees', $empId, ['branch' => 'branch_id', 'employee' => 'id']);
            $info = DB::one("SELECT d.name AS designation, dp.name AS department, b.name AS branch, CONCAT(m.first_name, ' ', COALESCE(m.last_name,'')) AS manager FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN departments dp ON dp.id = e.department_id LEFT JOIN branches b ON b.id = e.branch_id LEFT JOIN employees m ON m.id = e.reporting_manager_id WHERE e.id = ?", [$empId]);
            $st = \App\Services\PayrollService::structureFor($empId, date('Y-m-01'));
            $gross = $st ? Money::add($st['basic'], $st['hra'], $st['conveyance'], $st['special_allowance'], $st['other_earnings']) : null;
            if (in_array($tpl['type'], ['experience', 'relieving'], true) && !$e['exit_date']) throw ValidationException::one('template_id', 'Record the exit / last working day before issuing this letter.');
            $vars += ['{{employee_name}}' => trim($e['first_name'] . ' ' . $e['last_name']), '{{employee_code}}' => $e['employee_code'], '{{designation}}' => $info['designation'] ?? '', '{{department}}' => $info['department'] ?? '',
                '{{branch}}' => $info['branch'] ?? '', '{{joining_date}}' => fmt_date($e['joining_date']), '{{exit_date}}' => fmt_date($e['exit_date']), '{{manager_name}}' => trim((string) $info['manager']), '{{probation_months}}' => (string) ($e['probation_months'] ?? '—'),
                '{{ctc}}' => $ctcOverride ? Money::format($ctcOverride) : ($st && $st['ctc_annual'] ? Money::format($st['ctc_annual']) : '—'), '{{monthly_gross}}' => $gross ? Money::format($gross) : '—', '{{candidate_name}}' => trim($e['first_name'] . ' ' . $e['last_name'])];
        } elseif ($candId) {
            $c = DB::one('SELECT c.*, j.title, b.name AS branch, d.name AS designation FROM candidates c LEFT JOIN recruitment_jobs j ON j.id = c.job_id LEFT JOIN branches b ON b.id = j.branch_id LEFT JOIN designations d ON d.id = j.designation_id WHERE c.id = ?', [$candId]) ?? throw new HttpException(404);
            $vars += ['{{candidate_name}}' => $c['name'], '{{employee_name}}' => $c['name'], '{{designation}}' => $c['designation'] ?? $c['title'] ?? '', '{{branch}}' => $c['branch'] ?? '', '{{joining_date}}' => fmt_date($c['expected_joining_date']),
                '{{ctc}}' => Money::format($ctcOverride ?: ($c['offered_ctc'] ?? 0)), '{{employee_code}}' => '', '{{department}}' => '', '{{manager_name}}' => '', '{{probation_months}}' => '', '{{exit_date}}' => '', '{{monthly_gross}}' => ''];
        } else throw ValidationException::one('template_id', 'Choose an employee or candidate.');
        $safe = array_map(fn($v) => e($v), $vars);
        $body = strtr($tpl['body'], $safe);
        $no = Numbering::next('letter', $date);
        $pdf = Pdf::render('<div class="letter"><p class="right muted">Ref: ' . e($no) . '</p>' . $body . '</div>');
        $id = DB::transaction(function () use ($pdf, $tpl, $no, $empId, $candId) {
            $fid = Files::storeContent($pdf, 'letters', $tpl['type'] . '-' . $no . '.pdf', 'application/pdf');
            $id = DB::insert('generated_letters', ['letter_no' => $no, 'template_id' => $tpl['id'], 'type' => $tpl['type'], 'employee_id' => $empId, 'candidate_id' => $candId, 'file_id' => $fid, 'generated_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            if ($candId && $tpl['type'] === 'offer') DB::query("UPDATE candidates SET stage = 'offered' WHERE id = ? AND stage = 'selected'", [$candId]);
            if ($empId) DB::insert('employee_events', ['employee_id' => $empId, 'event_type' => 'document', 'title' => (self::TYPES[$tpl['type']] ?? 'Letter') . ' issued (' . $no . ')', 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s'), 'effective_date' => date('Y-m-d')]);
            Audit::log('generate', 'letters', $id, null, ['type' => $tpl['type'], 'no' => $no]);
            return $id;
        });
        Response::success('Letter ' . $no . ' generated.', '/letters/' . $id . '/download');
    }

    public function downloadLetter(int $id): void
    {
        $l = DB::one('SELECT * FROM generated_letters WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $own = $l['employee_id'] && (int) $l['employee_id'] === Auth::employeeId();
        if (!$own) {
            Auth::authorize('recruitment.letters');
            if ($l['employee_id']) Scope::assert('employees', (int) $l['employee_id'], ['branch' => 'branch_id', 'employee' => 'id']);
        }
        Audit::log('download', 'letters', $id);
        Files::serve((int) $l['file_id'], false);
    }
}
