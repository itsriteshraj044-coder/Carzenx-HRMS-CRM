<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Computes KPI achievement directly from CRM / HR records (no manually typed statistics). */
final class PerformanceService
{
    /** Achieved value for a KPI metric for a user/employee/branch/partner over a period. */
    public static function achieved(string $metric, string $from, string $to, array $who): float
    {
        $to2 = date('Y-m-d', strtotime($to . ' +1 day'));
        [$leadCond, $leadP] = self::cond('l', $who, 'assigned_to');
        [$appCond, $appP] = self::cond('la', $who, 'sales_owner_id');
        return (float) match ($metric) {
            'leads_created' => DB::value("SELECT COUNT(*) FROM leads l WHERE l.deleted_at IS NULL AND l.created_at >= ? AND l.created_at < ? AND {$leadCond}", [$from, $to2, ...$leadP]),
            'leads_converted' => DB::value("SELECT COUNT(*) FROM leads l WHERE l.deleted_at IS NULL AND l.converted_at >= ? AND l.converted_at < ? AND {$leadCond}", [$from, $to2, ...$leadP]),
            'applications_created' => DB::value("SELECT COUNT(*) FROM loan_applications la WHERE la.deleted_at IS NULL AND la.created_at >= ? AND la.created_at < ? AND {$appCond}", [$from, $to2, ...$appP]),
            'applications_submitted' => DB::value("SELECT COUNT(DISTINCT la.id) FROM bank_submissions bs JOIN loan_applications la ON la.id = bs.loan_application_id WHERE la.deleted_at IS NULL AND bs.submitted_at >= ? AND bs.submitted_at < ? AND {$appCond}", [$from, $to2, ...$appP]),
            'disbursement_count' => DB::value("SELECT COUNT(*) FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$appCond}", [$from, $to, ...$appP]),
            'disbursement_amount' => DB::value("SELECT COALESCE(SUM(la.disbursed_amount), 0) FROM loan_applications la WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ? AND {$appCond}", [$from, $to, ...$appP]),
            'followups_completed' => isset($who['user_id']) ? DB::value("SELECT COUNT(*) FROM follow_ups WHERE assigned_to = ? AND status = 'completed' AND completed_at >= ? AND completed_at < ?", [$who['user_id'], $from, $to2])
                : (isset($who['branch_id']) ? DB::value("SELECT COUNT(*) FROM follow_ups WHERE branch_id = ? AND status = 'completed' AND completed_at >= ? AND completed_at < ?", [$who['branch_id'], $from, $to2]) : 0),
            default => 0,
        };
    }

    private static function cond(string $a, array $who, string $ownerCol): array
    {
        if (isset($who['user_id'])) return ["{$a}.{$ownerCol} = ?", [$who['user_id']]];
        if (isset($who['branch_id'])) return ["{$a}.branch_id = ?", [$who['branch_id']]];
        if (isset($who['dsa_partner_id'])) return ["{$a}.dsa_partner_id = ?", [$who['dsa_partner_id']]];
        if (isset($who['dealer_id'])) return ["{$a}.dealer_id = ?", [$who['dealer_id']]];
        return ['1=0', []];
    }

    /** Target rows with achieved value + percentage. */
    public static function targetsWithProgress(array $targets): array
    {
        foreach ($targets as &$t) {
            $who = match ($t['assignee_type']) {
                'employee' => ['user_id' => (int) DB::value('SELECT user_id FROM employees WHERE id = ?', [$t['employee_id']])],
                'branch' => ['branch_id' => (int) $t['branch_id']],
                'dsa' => ['dsa_partner_id' => (int) $t['dsa_partner_id']],
                default => ['dealer_id' => (int) $t['dealer_id']],
            };
            $t['achieved'] = $t['metric'] === 'manual' ? (float) ($t['manual_achieved'] ?? 0) : self::achieved($t['metric'], $t['period_start'], $t['period_end'], $who);
            $t['pct'] = (float) $t['target_value'] > 0 ? round($t['achieved'] / (float) $t['target_value'] * 100, 1) : 0;
        }
        return $targets;
    }

    /** Leaderboard of sales users by disbursement amount in the period. */
    public static function leaderboard(string $from, string $to, ?array $userIds = null, int $limit = 10): array
    {
        $sql = "SELECT u.id, u.name, COUNT(la.id) AS cases, COALESCE(SUM(la.disbursed_amount), 0) AS amount
                FROM loan_applications la JOIN users u ON u.id = la.sales_owner_id
                WHERE la.deleted_at IS NULL AND la.disbursement_date BETWEEN ? AND ?";
        $p = [$from, $to];
        if ($userIds !== null) { $sql .= ' AND u.id IN (' . DB::in($userIds) . ')'; array_push($p, ...$userIds); }
        $rows = DB::all($sql . ' GROUP BY u.id, u.name ORDER BY amount DESC LIMIT ' . (int) $limit, $p);
        foreach ($rows as &$r) {
            $r['leads'] = (int) DB::value('SELECT COUNT(*) FROM leads WHERE assigned_to = ? AND created_at BETWEEN ? AND ? AND deleted_at IS NULL', [$r['id'], $from, $to . ' 23:59:59']);
            $r['converted'] = (int) DB::value('SELECT COUNT(*) FROM leads WHERE assigned_to = ? AND converted_at BETWEEN ? AND ? AND deleted_at IS NULL', [$r['id'], $from, $to . ' 23:59:59']);
        }
        return $rows;
    }
}
