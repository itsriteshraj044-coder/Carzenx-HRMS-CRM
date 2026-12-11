<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Settings;
use App\Core\ValidationException;

final class LeadService
{
    public const SCOPE = ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by'], 'dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id'];

    public static function stage(string $code): array
    {
        return DB::one('SELECT * FROM workflow_stages WHERE code = ?', [$code]) ?? throw new \RuntimeException("Workflow stage {$code} missing");
    }

    public static function initialStage(string $entity): array
    {
        return DB::one('SELECT * FROM workflow_stages WHERE entity = ? AND is_initial = 1 AND is_active = 1 ORDER BY sort_order LIMIT 1', [$entity])
            ?? DB::one('SELECT * FROM workflow_stages WHERE entity = ? AND is_active = 1 ORDER BY sort_order LIMIT 1', [$entity]);
    }

    /** Leads with the same mobile (or alternate) inside the configured window. */
    public static function duplicates(string $mobile, ?int $exceptId = null): array
    {
        $days = (int) Settings::get('leads.duplicate_window_days', 90);
        $sql = 'SELECT l.id, l.lead_code, l.name, l.created_at, l.assigned_to, u.name AS owner, ws.name AS stage FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN users u ON u.id = l.assigned_to
                WHERE l.deleted_at IS NULL AND l.merged_into_id IS NULL AND (l.mobile = ? OR l.alt_mobile = ?) AND l.id <> ?';
        $p = [$mobile, $mobile, $exceptId ?? 0];
        if ($days > 0) { $sql .= ' AND l.created_at >= ?'; $p[] = date('Y-m-d', strtotime("-{$days} days")); }
        return DB::all($sql . ' ORDER BY l.id DESC LIMIT 10', $p);
    }

    /**
     * Creates a lead. $method: manual | api | import | partner. Returns the new id.
     * Assignment: explicit assigned_to, else configured auto-assignment (round robin within branch).
     */
    public static function create(array $d, string $method = 'manual', array $consent = []): int
    {
        return DB::transaction(function () use ($d, $method, $consent) {
            $initial = self::initialStage('lead');
            $d['lead_code'] = Numbering::next('lead');
            $d['created_by'] = Auth::id();
            $assignee = $d['assigned_to'] ?? null;
            $noAuto = !empty($d['_no_auto']);
            unset($d['_no_auto']);
            $rr = false;
            if (!$assignee && !$noAuto && Settings::get('leads.auto_assign', 'round_robin') === 'round_robin') { $assignee = self::roundRobin($d['branch_id'] ?? null); $rr = (bool) $assignee; }
            $d['assigned_to'] = $assignee ?: null;
            $stage = $d['assigned_to'] ? self::stage('assigned') : $initial;
            $d['stage_id'] = $stage['id'];
            $d['last_activity_at'] = date('Y-m-d H:i:s');
            $d['consent_given'] = !empty($consent) ? 1 : (int) ($d['consent_given'] ?? 0);
            $tags = $d['tags'] ?? [];
            unset($d['tags']);
            $id = DB::insert('leads', $d);
            DB::insert('lead_status_history', ['lead_id' => $id, 'from_stage_id' => null, 'to_stage_id' => $stage['id'], 'changed_by' => Auth::id(), 'remarks' => 'Lead created (' . $method . ')', 'created_at' => date('Y-m-d H:i:s')]);
            self::activity($id, 'system', 'Lead created via ' . str_replace('_', ' ', $method));
            if ($d['assigned_to']) {
                DB::insert('lead_assignments', ['lead_id' => $id, 'from_user_id' => null, 'to_user_id' => $d['assigned_to'], 'assigned_by' => Auth::id(), 'method' => in_array($method, ['api', 'import'], true) ? $method : ($rr ? 'round_robin' : 'manual'), 'created_at' => date('Y-m-d H:i:s')]);
                if ((int) $d['assigned_to'] !== (int) Auth::id()) Notifier::send((int) $d['assigned_to'], 'lead_assigned', 'New lead assigned: ' . $d['name'], ($d['city'] ?? '') . ' · ' . ($d['mobile'] ?? ''), '/leads/' . $id);
            }
            foreach (array_slice(array_unique(array_filter(array_map(fn($t) => mb_strtolower(trim((string) $t)), (array) $tags))), 0, 10) as $tag) DB::query('INSERT IGNORE INTO lead_tags (lead_id, tag) VALUES (?, ?)', [$id, mb_substr($tag, 0, 40)]);
            if ($consent) DB::insert('consent_records', $consent + ['subject_type' => 'lead', 'subject_id' => $id, 'recorded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            Audit::log('create', 'leads', $id, null, $d);
            return $id;
        });
    }

    /** Picks the next active sales user in the branch (users holding leads.edit, ordered by id). */
    public static function roundRobin(?int $branchId): ?int
    {
        $sql = "SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                JOIN role_permissions rp ON rp.role_id = r.id JOIN permissions p ON p.id = rp.permission_id
                LEFT JOIN employees e ON e.user_id = u.id
                WHERE u.status = 'active' AND u.deleted_at IS NULL AND p.`key` = 'leads.edit' AND r.portal = 'staff' AND r.slug IN ('sales_executive','telecaller')
                AND (e.id IS NULL OR e.status NOT IN ('notice','resigned','terminated','exited','inactive'))";
        $p = [];
        if ($branchId) { $sql .= ' AND (u.branch_id = ? OR u.id IN (SELECT user_id FROM user_branches WHERE branch_id = ?))'; array_push($p, $branchId, $branchId); }
        $users = array_map('intval', DB::column($sql . ' ORDER BY u.id', $p));
        if (!$users) return null;
        $key = 'lead_rr_' . ($branchId ?: 0);
        $last = (int) DB::value('SELECT last_user_id FROM assignment_state WHERE scope_key = ? FOR UPDATE', [$key]);
        $next = $users[0];
        foreach ($users as $u) if ($u > $last) { $next = $u; break; }
        DB::query('INSERT INTO assignment_state (scope_key, last_user_id, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE last_user_id = VALUES(last_user_id), updated_at = NOW()', [$key, $next]);
        return $next;
    }

    public static function activity(int $leadId, string $type, string $title, ?string $body = null): void
    {
        DB::insert('lead_activities', ['lead_id' => $leadId, 'user_id' => Auth::id(), 'type' => $type, 'title' => mb_substr($title, 0, 190), 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]);
        DB::query('UPDATE leads SET last_activity_at = NOW() WHERE id = ?', [$leadId]);
    }

    public static function allowedTransitions(int $stageId): array
    {
        return DB::all('SELECT ws.* FROM workflow_transitions t JOIN workflow_stages ws ON ws.id = t.to_stage_id WHERE t.from_stage_id = ? AND ws.is_active = 1 ORDER BY ws.sort_order', [$stageId]);
    }

    public static function changeStage(array $lead, int $toStageId, ?string $remarks): array
    {
        $to = DB::one("SELECT * FROM workflow_stages WHERE id = ? AND entity = 'lead' AND is_active = 1", [$toStageId]) ?? throw ValidationException::one('stage_id', 'Invalid stage.');
        if ((int) $lead['stage_id'] === $toStageId) throw ValidationException::one('stage_id', 'The lead is already at this stage.');
        if ($to['code'] === 'converted') throw ValidationException::one('stage_id', 'Use “Convert to application” to convert a lead.');
        $ok = (bool) DB::value('SELECT COUNT(*) FROM workflow_transitions WHERE from_stage_id = ? AND to_stage_id = ?', [$lead['stage_id'], $toStageId]);
        if (!$ok) throw ValidationException::one('stage_id', 'This stage change is not allowed by the configured workflow.');
        if ((int) $to['requires_remarks'] && !$remarks) throw ValidationException::one('remarks', 'Remarks are required for “' . $to['name'] . '”.');
        DB::transaction(function () use ($lead, $to, $remarks) {
            $upd = ['stage_id' => $to['id']];
            if ($to['outcome'] === 'lost') $upd['lost_reason'] = $remarks;
            DB::update('leads', $upd, 'id = ?', [$lead['id']]);
            DB::insert('lead_status_history', ['lead_id' => $lead['id'], 'from_stage_id' => $lead['stage_id'], 'to_stage_id' => $to['id'], 'changed_by' => Auth::id(), 'remarks' => $remarks, 'created_at' => date('Y-m-d H:i:s')]);
            self::activity((int) $lead['id'], 'stage_change', 'Stage changed to ' . $to['name'], $remarks);
            Audit::log('stage', 'leads', (int) $lead['id'], ['stage_id' => $lead['stage_id']], ['stage_id' => $to['id'], 'remarks' => $remarks]);
        });
        return $to;
    }

    public static function assign(array $lead, ?int $userId, string $method = 'manual', ?string $remarks = null): void
    {
        if ($userId && !DB::value("SELECT COUNT(*) FROM users WHERE id = ? AND status = 'active' AND deleted_at IS NULL", [$userId])) throw ValidationException::one('assigned_to', 'Select an active user.');
        if ((int) $lead['assigned_to'] === (int) $userId) return;
        DB::transaction(function () use ($lead, $userId, $method, $remarks) {
            $upd = ['assigned_to' => $userId];
            $newStage = null;
            $cur = DB::find('workflow_stages', (int) $lead['stage_id']);
            if ($userId && $cur['code'] === 'new_lead') { $newStage = self::stage('assigned'); $upd['stage_id'] = $newStage['id']; }
            DB::update('leads', $upd, 'id = ?', [$lead['id']]);
            DB::insert('lead_assignments', ['lead_id' => $lead['id'], 'from_user_id' => $lead['assigned_to'], 'to_user_id' => $userId, 'assigned_by' => Auth::id(), 'method' => $lead['assigned_to'] ? ($method === 'manual' ? 'reassign' : $method) : $method, 'remarks' => $remarks, 'created_at' => date('Y-m-d H:i:s')]);
            if ($newStage) DB::insert('lead_status_history', ['lead_id' => $lead['id'], 'from_stage_id' => $lead['stage_id'], 'to_stage_id' => $newStage['id'], 'changed_by' => Auth::id(), 'remarks' => 'Assigned', 'created_at' => date('Y-m-d H:i:s')]);
            $name = $userId ? DB::value('SELECT name FROM users WHERE id = ?', [$userId]) : 'nobody';
            self::activity((int) $lead['id'], 'assignment', 'Assigned to ' . $name, $remarks);
            DB::query("UPDATE follow_ups SET assigned_to = ? WHERE related_type = 'lead' AND related_id = ? AND status = 'pending' AND ? IS NOT NULL", [$userId, $lead['id'], $userId]);
            Audit::log('assign', 'leads', (int) $lead['id'], ['assigned_to' => $lead['assigned_to']], ['assigned_to' => $userId]);
            if ($userId && $userId !== Auth::id()) Notifier::send($userId, 'lead_assigned', 'Lead assigned: ' . $lead['name'], $lead['lead_code'] . ' · ' . $lead['mobile'], '/leads/' . $lead['id']);
        });
    }

    /** Merges $dupe into $keep: moves activities, follow-ups, documents and tags; dupe is archived with a pointer. */
    public static function merge(array $keep, array $dupe): void
    {
        if ((int) $keep['id'] === (int) $dupe['id']) throw ValidationException::one('merge_into', 'Choose a different lead.');
        if ($dupe['converted_at']) throw ValidationException::one('merge_into', 'A converted lead cannot be merged into another lead.');
        DB::transaction(function () use ($keep, $dupe) {
            DB::query('UPDATE lead_activities SET lead_id = ? WHERE lead_id = ?', [$keep['id'], $dupe['id']]);
            DB::query("UPDATE follow_ups SET related_id = ? WHERE related_type = 'lead' AND related_id = ?", [$keep['id'], $dupe['id']]);
            DB::query('UPDATE loan_documents SET lead_id = ? WHERE lead_id = ?', [$keep['id'], $dupe['id']]);
            DB::query('INSERT IGNORE INTO lead_tags (lead_id, tag) SELECT ?, tag FROM lead_tags WHERE lead_id = ?', [$keep['id'], $dupe['id']]);
            DB::query("UPDATE consent_records SET subject_id = ? WHERE subject_type = 'lead' AND subject_id = ?", [$keep['id'], $dupe['id']]);
            $fill = [];
            foreach (['email', 'alt_mobile', 'city', 'state', 'pincode', 'address', 'employment_type', 'monthly_income', 'loan_amount', 'loan_product_id', 'vehicle_make', 'vehicle_model', 'vehicle_year', 'vehicle_value', 'dealer_id', 'dsa_partner_id'] as $c) {
                if (($keep[$c] ?? null) === null && ($dupe[$c] ?? null) !== null) $fill[$c] = $dupe[$c];
            }
            if ($fill) DB::update('leads', $fill, 'id = ?', [$keep['id']]);
            DB::update('leads', ['merged_into_id' => $keep['id'], 'archived_at' => date('Y-m-d H:i:s')], 'id = ?', [$dupe['id']]);
            self::activity((int) $keep['id'], 'merge', 'Merged duplicate lead ' . $dupe['lead_code'], 'Filled: ' . (implode(', ', array_keys($fill)) ?: 'nothing'));
            Audit::log('merge', 'leads', (int) $keep['id'], ['merged' => $dupe['lead_code']], $fill + ['merged_lead_id' => $dupe['id']]);
        });
    }
}
