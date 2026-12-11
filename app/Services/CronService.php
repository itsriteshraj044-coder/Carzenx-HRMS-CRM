<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Mailer;
use App\Core\Notifier;
use App\Core\RateLimiter;
use App\Core\Settings;

/**
 * Scheduled jobs for Hostinger cron (every 5 minutes). Each job is short and idempotent;
 * a file lock prevents overlapping runs. No persistent workers are required.
 */
final class CronService
{
    public static function run(): array
    {
        $lock = fopen(STORAGE_PATH . '/cache/cron.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['skipped' => 'another run in progress'];
        $results = [];
        $jobs = [
            'email_queue' => fn() => Mailer::processQueue(40),
            'followup_reminders' => [self::class, 'followupReminders'],
            'task_reminders' => [self::class, 'taskReminders'],
            'document_expiry' => [self::class, 'documentExpiry'],
            'announcements' => [self::class, 'announcements'],
            'leave_accrual' => [self::class, 'leaveAccrual'],
            'housekeeping' => [self::class, 'housekeeping'],
            'auto_backup' => [self::class, 'autoBackup'],
        ];
        foreach ($jobs as $name => $fn) {
            $id = DB::insert('cron_runs', ['job' => $name, 'started_at' => date('Y-m-d H:i:s'), 'status' => 'running']);
            try {
                $out = $fn();
                DB::update('cron_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'ok', 'output' => mb_substr(json_encode($out) ?: '', 0, 1000)], 'id = ?', [$id]);
                $results[$name] = $out;
            } catch (\Throwable $e) {
                \App\Core\ErrorHandler::log($e);
                DB::update('cron_runs', ['finished_at' => date('Y-m-d H:i:s'), 'status' => 'failed', 'output' => mb_substr($e->getMessage(), 0, 1000)], 'id = ?', [$id]);
                $results[$name] = 'failed';
            }
        }
        DB::query("DELETE FROM cron_runs WHERE started_at < NOW() - INTERVAL 14 DAY");
        flock($lock, LOCK_UN);
        return $results;
    }

    private static function lastOk(string $job): ?string
    {
        return DB::value("SELECT MAX(started_at) FROM cron_runs WHERE job = ? AND status = 'ok'", [$job]);
    }

    public static function followupReminders(): array
    {
        $n = 0;
        foreach (DB::all("SELECT f.*, CASE WHEN f.related_type = 'lead' THEN (SELECT name FROM leads WHERE id = f.related_id) END AS lead_name FROM follow_ups f WHERE f.status = 'pending' AND f.reminded_at IS NULL AND f.scheduled_at BETWEEN NOW() AND NOW() + INTERVAL 30 MINUTE LIMIT 200") as $f) {
            Notifier::send((int) $f['assigned_to'], 'followup_due', 'Follow-up at ' . date('h:i A', strtotime($f['scheduled_at'])), ucfirst($f['type']) . ($f['lead_name'] ? ' · ' . $f['lead_name'] : '') . ($f['purpose'] ? ' · ' . $f['purpose'] : ''), '/follow-ups');
            DB::update('follow_ups', ['reminded_at' => date('Y-m-d H:i:s')], 'id = ?', [$f['id']]);
            $n++;
        }
        $hours = (int) Settings::get('leads.overdue_followup_hours', 0);
        $over = 0;
        if ($hours > 0 && date('i') < '05') { // once an hour
            foreach (DB::all("SELECT f.assigned_to, COUNT(*) c FROM follow_ups f WHERE f.status = 'pending' AND f.scheduled_at < NOW() - INTERVAL ? HOUR GROUP BY f.assigned_to", [$hours]) as $r) {
                Notifier::send((int) $r['assigned_to'], 'followup_overdue', $r['c'] . ' overdue follow-up(s)', 'Please update or reschedule them.', '/follow-ups?tab=overdue');
                $mgr = DB::value('SELECT m.user_id FROM employees e JOIN employees m ON m.id = e.reporting_manager_id WHERE e.user_id = ?', [$r['assigned_to']]);
                if ($mgr) Notifier::send((int) $mgr, 'followup_overdue', 'Team member has ' . $r['c'] . ' overdue follow-up(s)', (string) DB::value('SELECT name FROM users WHERE id = ?', [$r['assigned_to']]), '/follow-ups?tab=overdue&assigned_to=' . $r['assigned_to']);
                $over++;
            }
        }
        return ['reminded' => $n, 'overdue_alerts' => $over];
    }

    public static function taskReminders(): array
    {
        $n = 0;
        foreach (DB::all("SELECT * FROM tasks WHERE deleted_at IS NULL AND status NOT IN ('done','cancelled') AND reminded_at IS NULL AND ((reminder_at IS NOT NULL AND reminder_at <= NOW()) OR (reminder_at IS NULL AND due_at BETWEEN NOW() AND NOW() + INTERVAL 1 HOUR)) LIMIT 200") as $t) {
            if ($t['assigned_to']) Notifier::send((int) $t['assigned_to'], 'deadline', 'Task due: ' . $t['title'], $t['due_at'] ? 'Due ' . fmt_datetime($t['due_at']) : '', '/tasks/' . $t['id']);
            DB::update('tasks', ['reminded_at' => date('Y-m-d H:i:s')], 'id = ?', [$t['id']]);
            $n++;
        }
        return ['reminded' => $n];
    }

    public static function documentExpiry(): array
    {
        $last = self::lastOk('document_expiry');
        if ($last && date('Y-m-d', strtotime($last)) === date('Y-m-d')) return ['skipped' => 'already ran today'];
        $expired = DB::query("UPDATE loan_documents SET status = 'expired' WHERE expiry_date < CURDATE() AND status IN ('verified','pending') AND deleted_at IS NULL")->rowCount();
        $expired += DB::query("UPDATE employee_documents SET status = 'expired' WHERE expiry_date < CURDATE() AND status IN ('verified','pending') AND deleted_at IS NULL")->rowCount();
        $soon = DB::all("SELECT d.uploaded_by, COUNT(*) c FROM loan_documents d WHERE d.expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 15 DAY AND d.status = 'verified' AND d.deleted_at IS NULL AND d.uploaded_by IS NOT NULL GROUP BY d.uploaded_by");
        foreach ($soon as $s) Notifier::send((int) $s['uploaded_by'], 'documents_missing', $s['c'] . ' document(s) expiring within 15 days', 'Collect renewed documents.', '/documents?expiring=1');
        return ['expired' => $expired, 'expiring_alerts' => count($soon)];
    }

    public static function announcements(): array
    {
        $since = self::lastOk('announcements') ?? date('Y-m-d H:i:s', strtotime('-10 minutes'));
        $ids = DB::column('SELECT id FROM announcements WHERE deleted_at IS NULL AND publish_at > ? AND publish_at <= NOW() AND created_at < publish_at - INTERVAL 1 MINUTE', [$since]);
        foreach ($ids as $id) AnnouncementService::notify((int) $id);
        return ['published' => count($ids)];
    }

    public static function leaveAccrual(): array
    {
        $last = self::lastOk('leave_accrual');
        if ($last && date('Y-m', strtotime($last)) === date('Y-m')) return ['skipped' => 'already ran this month'];
        $fy = LeaveService::fyYear();
        $types = DB::column('SELECT id FROM leave_types WHERE is_active = 1 AND accrual <> \'none\' AND annual_quota > 0');
        $n = 0;
        foreach (DB::column("SELECT id FROM employees WHERE deleted_at IS NULL AND status NOT IN ('exited','terminated','resigned','inactive')") as $e) {
            foreach ($types as $t) LeaveService::ensureBalance((int) $e, (int) $t, $fy);
            $n++;
        }
        return ['employees' => $n];
    }

    public static function housekeeping(): array
    {
        $last = self::lastOk('housekeeping');
        if ($last && date('Y-m-d', strtotime($last)) === date('Y-m-d')) return ['skipped' => 'already ran today'];
        RateLimiter::purge();
        $r = ['sessions' => DB::query('DELETE FROM user_sessions WHERE revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 30 DAY')->rowCount()];
        $r['otps'] = DB::query('DELETE FROM login_otps WHERE created_at < NOW() - INTERVAL 7 DAY')->rowCount();
        $r['resets'] = DB::query('DELETE FROM password_resets WHERE created_at < NOW() - INTERVAL 7 DAY')->rowCount();
        $r['emails'] = DB::query("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 30 DAY")->rowCount();
        if (($d = (int) Settings::get('retention.api_log_days', 0)) > 0) $r['api_logs'] = DB::query('DELETE FROM api_logs WHERE created_at < NOW() - INTERVAL ? DAY', [$d])->rowCount();
        if (($d = (int) Settings::get('retention.audit_log_days', 0)) > 0) $r['audit_logs'] = DB::query('DELETE FROM audit_logs WHERE created_at < NOW() - INTERVAL ? DAY', [$d])->rowCount();
        if (($y = (int) Settings::get('retention.customer_years', 0)) > 0) {
            $r['customers_flagged'] = DB::query("UPDATE customers c SET c.retention_until = CURDATE() WHERE c.deleted_at IS NULL AND c.retention_until IS NULL AND c.updated_at < NOW() - INTERVAL ? YEAR
                AND NOT EXISTS (SELECT 1 FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.customer_id = c.id AND ws.is_terminal = 0)", [$y])->rowCount();
        }
        foreach (glob(STORAGE_PATH . '/tmp/*') ?: [] as $f) if (is_file($f) && filemtime($f) < time() - 86400) @unlink($f);
        foreach (glob(STORAGE_PATH . '/cache/sessions/sess_*') ?: [] as $f) if (filemtime($f) < time() - 86400 * 2) @unlink($f);
        return $r;
    }

    public static function autoBackup(): array
    {
        if (Settings::get('backup.auto_enabled', '0') !== '1') return ['skipped' => 'disabled'];
        $last = DB::value("SELECT MAX(created_at) FROM backups WHERE type = 'database' AND status = 'completed' AND trigger_type = 'cron'");
        $interval = Settings::get('backup.auto_frequency', 'daily') === 'weekly' ? 7 * 86400 : 86400;
        if ($last && time() - strtotime($last) < $interval - 600) return ['skipped' => 'not due'];
        if ((int) date('G') > 5 && $last) return ['skipped' => 'waiting for off-peak window (00:00-05:59)'];
        return ['backup_id' => BackupService::database('cron')];
    }
}
