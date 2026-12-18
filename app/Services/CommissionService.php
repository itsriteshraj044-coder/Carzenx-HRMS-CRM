<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Money as M;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\ValidationException;

/**
 * Commission calculation and lifecycle.
 * - Rules are matched by party, lender, product, branch and the disbursement date (most specific wins, then priority).
 * - Each commission stores a text snapshot of the rule used, so later rule edits never change history.
 * - One commission per (submission, direction, party) — enforced by a unique key.
 * - Completed records are never edited; corrections go through approved adjustments / reversals.
 */
final class CommissionService
{
    public static function findRule(string $partyType, array $ctx, ?array $specific = null): ?array
    {
        $sql = 'SELECT * FROM commission_rules WHERE deleted_at IS NULL AND is_active = 1 AND party_type = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
                AND (bank_partner_id IS NULL OR bank_partner_id = ?) AND (loan_product_id IS NULL OR loan_product_id = ?) AND (branch_id IS NULL OR branch_id = ?)';
        $p = [$partyType, $ctx['date'], $ctx['date'], $ctx['bank_id'], $ctx['product_id'], $ctx['branch_id'] ?? 0];
        $col = ['dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id', 'distributor' => 'distributor_id', 'employee' => 'employee_id', 'team_leader' => 'employee_id'][$partyType] ?? null;
        if ($col) { $sql .= " AND ({$col} IS NULL OR {$col} = ?)"; $p[] = $specific['id'] ?? 0; }
        $score = '(bank_partner_id IS NOT NULL) * 4 + (loan_product_id IS NOT NULL) * 2 + (branch_id IS NOT NULL)' . ($col ? " + ({$col} IS NOT NULL) * 8" : '');
        return DB::one($sql . " ORDER BY {$score} DESC, priority DESC, effective_from DESC, id DESC LIMIT 1", $p);
    }

    public static function amount(array $rule, string $base): array
    {
        $type = $rule['calc_type'];
        $rate = $rule['value'];
        if ($type === 'slab') {
            $slab = DB::one('SELECT * FROM commission_rule_slabs WHERE rule_id = ? AND min_amount <= ? AND (max_amount IS NULL OR max_amount >= ?) ORDER BY min_amount DESC LIMIT 1', [$rule['id'], $base, $base]);
            if (!$slab) return ['0.00', 'slab', null, 'No slab covers ' . M::format($base)];
            $type = $slab['calc_type'];
            $rate = $slab['value'];
        }
        $gross = $type === 'percent' ? M::pct($base, $rate) : M::round(M::n($rate));
        if ($rule['min_amount'] !== null) $gross = M::max($gross, $rule['min_amount']);
        if ($rule['max_amount'] !== null) $gross = M::min($gross, $rule['max_amount']);
        return [$gross, $rule['calc_type'], $rate, null];
    }

    private static function snapshot(array $rule, ?string $rate, string $base): string
    {
        $v = $rule['calc_type'] === 'slab' ? 'slab (' . rtrim(rtrim((string) $rate, '0'), '.') . ')' : ($rule['calc_type'] === 'percent' ? rtrim(rtrim((string) $rule['value'], '0'), '.') . '%' : M::format($rule['value']));
        return "Rule #{$rule['id']} \"{$rule['name']}\": {$v} on " . str_replace('_', ' ', $rule['base']) . ' ' . M::format($base)
            . ($rule['min_amount'] !== null ? ', min ' . M::format($rule['min_amount']) : '') . ($rule['max_amount'] !== null ? ', cap ' . M::format($rule['max_amount']) : '')
            . ($rule['tds_percent'] !== null ? ', TDS ' . $rule['tds_percent'] . '%' : '') . '; effective ' . $rule['effective_from'] . ($rule['effective_to'] ? ' to ' . $rule['effective_to'] : '');
    }

    /** Builds the list of commissions that would be created for a disbursed submission (no writes). */
    public static function preview(array $bs): array
    {
        if ($bs['status'] !== 'disbursed' || !$bs['disbursed_amount']) throw ValidationException::one('_', 'Commissions are calculated only after disbursement is recorded.');
        $app = DB::find('loan_applications', (int) $bs['loan_application_id']);
        $ctx = ['date' => $bs['disbursement_date'], 'bank_id' => (int) $bs['bank_partner_id'], 'product_id' => (int) $app['loan_product_id'], 'branch_id' => (int) $app['branch_id']];
        $disb = M::round(M::n($bs['disbursed_amount']));
        $out = [];
        $bank = DB::one('SELECT id, name FROM bank_partners WHERE id = ?', [$bs['bank_partner_id']]);
        $bankGross = null;
        $add = function (string $type, string $dir, array $party, string $name) use (&$out, $ctx, $disb, &$bankGross) {
            $rule = self::findRule($type, $ctx, $party);
            if (!$rule) { $out[] = ['party_type' => $type, 'direction' => $dir, 'party_id' => $party['id'], 'party_name' => $name, 'rule' => null, 'note' => 'No matching active rule — nothing will be created']; return; }
            if ($rule['base'] === 'bank_commission' && $bankGross === null) { $out[] = ['party_type' => $type, 'direction' => $dir, 'party_id' => $party['id'], 'party_name' => $name, 'rule' => $rule, 'note' => 'Rule is based on lender commission, but no lender commission rule matched']; return; }
            $base = $rule['base'] === 'bank_commission' ? $bankGross : $disb;
            [$gross, $calc, $rate, $note] = self::amount($rule, $base);
            if ($type === 'bank') $bankGross = $gross;
            $tdsPct = $dir === 'payable' && $rule['tds_percent'] !== null ? (string) $rule['tds_percent'] : '0';
            $tds = M::pct($gross, $tdsPct);
            $out[] = ['party_type' => $type, 'direction' => $dir, 'party_id' => (int) $party['id'], 'party_name' => $name, 'rule' => $rule, 'rule_id' => (int) $rule['id'], 'calc_type' => $calc, 'rate' => $rate, 'base_amount' => $base,
                'gross_amount' => $gross, 'tds_percent' => $tdsPct, 'tds_amount' => $tds, 'net_amount' => M::sub($gross, $tds), 'rule_snapshot' => self::snapshot($rule, $rate, $base), 'note' => $note];
        };
        $add('bank', 'receivable', $bank, $bank['name']);
        foreach ([['dsa', 'dsa_partner_id', 'dsa_partners', 'name'], ['dealer', 'dealer_id', 'dealers', 'showroom_name']] as [$type, $col, $table, $nameCol]) {
            if (!$app[$col]) continue;
            $party = DB::one("SELECT id, {$nameCol} AS n, distributor_id FROM {$table} WHERE id = ?", [$app[$col]]);
            $add($type, 'payable', $party, $party['n']);
            if ($party['distributor_id']) {
                $dist = DB::one('SELECT id, name FROM distributors WHERE id = ?', [$party['distributor_id']]);
                if ($dist && !array_filter($out, fn($o) => $o['party_type'] === 'distributor' && $o['party_id'] === (int) $dist['id'])) $add('distributor', 'payable', $dist, $dist['name']);
            }
        }
        if ($app['sales_owner_id'] && ($emp = DB::one("SELECT id, CONCAT(first_name, ' ', COALESCE(last_name,'')) AS n, reporting_manager_id FROM employees WHERE user_id = ?", [$app['sales_owner_id']]))) {
            $add('employee', 'payable', $emp, trim($emp['n']));
            if ($emp['reporting_manager_id'] && ($tl = DB::one("SELECT e.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name,'')) AS n FROM employees e JOIN user_roles ur ON ur.user_id = e.user_id JOIN roles r ON r.id = ur.role_id AND r.slug = 'team_leader' WHERE e.id = ?", [$emp['reporting_manager_id']]))) {
                $add('team_leader', 'payable', $tl, trim($tl['n']));
            }
        }
        if ($app['branch_id']) { $b = DB::one('SELECT id, name FROM branches WHERE id = ?', [$app['branch_id']]); $add('branch', 'payable', $b, $b['name'] . ' (branch incentive)'); }
        foreach ($out as &$o) $o['exists'] = isset($o['rule_id']) && (bool) DB::value('SELECT COUNT(*) FROM commissions WHERE bank_submission_id = ? AND direction = ? AND party_type = ? AND party_id = ?', [$bs['id'], $o['direction'], $o['party_type'], $o['party_id']]);
        return $out;
    }

    public static function calculate(array $bs): int
    {
        $created = 0;
        DB::transaction(function () use ($bs, &$created) {
            DB::one('SELECT id FROM bank_submissions WHERE id = ? FOR UPDATE', [$bs['id']]); // serialise concurrent calculations
            $app = DB::find('loan_applications', (int) $bs['loan_application_id']);
            foreach (self::preview($bs) as $o) {
                if (!isset($o['rule_id']) || $o['exists'] || M::isZero($o['gross_amount'])) continue;
                try {
                    $id = DB::insert('commissions', [
                        'commission_no' => Numbering::next('commission', $bs['disbursement_date']), 'loan_application_id' => $app['id'], 'bank_submission_id' => $bs['id'], 'direction' => $o['direction'],
                        'party_type' => $o['party_type'], 'party_id' => $o['party_id'], 'party_name' => mb_substr($o['party_name'], 0, 190), 'branch_id' => $app['branch_id'], 'rule_id' => $o['rule_id'], 'rule_snapshot' => $o['rule_snapshot'],
                        'calc_type' => $o['calc_type'], 'rate' => $o['rate'], 'base_amount' => $o['base_amount'], 'gross_amount' => $o['gross_amount'], 'tds_percent' => $o['tds_percent'], 'tds_amount' => $o['tds_amount'],
                        'net_amount' => $o['net_amount'], 'disbursement_date' => $bs['disbursement_date'], 'status' => 'calculated', 'created_by' => Auth::id(),
                    ]);
                    Audit::log('calculate', 'commissions', $id, null, ['snapshot' => $o['rule_snapshot'], 'net' => $o['net_amount']]);
                    $created++;
                } catch (\PDOException $e) {
                    if ($e->getCode() !== '23000') throw $e; // duplicate created concurrently — ignore
                }
            }
            if ($created) {
                LoanService::advanceTo((int) $app['id'], 'commission_pending', 'Commissions calculated');
                Notifier::toPermission('commissions.approve', 'commission', 'Commissions awaiting approval', $app['application_no'] . ': ' . $created . ' record(s)', '/commissions?status=calculated');
            }
        });
        return $created;
    }

    /** Amount already settled through paid payouts. */
    public static function paidOut(int $commissionId): string
    {
        return M::round(M::n(DB::value("SELECT COALESCE(SUM(pi.net_amount), 0) FROM payout_items pi JOIN payouts p ON p.id = pi.payout_id WHERE pi.commission_id = ? AND p.status = 'paid'", [$commissionId])));
    }

    public static function outstanding(array $c): string
    {
        return M::sub($c['net_amount'], self::paidOut((int) $c['id']));
    }

    public static function approve(int $id): void
    {
        DB::transaction(function () use ($id) {
            $c = DB::one('SELECT * FROM commissions WHERE id = ? FOR UPDATE', [$id]) ?? throw new \App\Core\HttpException(404);
            if ($c['status'] !== 'calculated') throw ValidationException::one('_', 'Only calculated commissions can be approved.');
            if ((int) $c['created_by'] === Auth::id() && !Auth::isSuper()) throw ValidationException::one('_', 'A different user must approve commissions they calculated (maker-checker).');
            DB::update('commissions', ['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            Audit::log('approve', 'commissions', $id, ['status' => 'calculated'], ['status' => 'approved']);
        });
    }

    public static function receipt(int $id, array $d, ?int $fileId): void
    {
        DB::transaction(function () use ($id, $d, $fileId) {
            $c = DB::one('SELECT * FROM commissions WHERE id = ? FOR UPDATE', [$id]) ?? throw new \App\Core\HttpException(404);
            if ($c['direction'] !== 'receivable') throw ValidationException::one('amount', 'Receipts apply to lender commissions only.');
            if (!in_array($c['status'], ['approved', 'partially_received'], true)) throw ValidationException::one('amount', 'Approve the commission before recording receipts.');
            if (DB::value('SELECT COUNT(*) FROM commission_receipts WHERE commission_id = ? AND reference = ?', [$id, $d['reference']])) throw ValidationException::one('reference', 'This reference is already recorded for this commission.');
            $new = M::add($c['received_amount'], $d['amount']);
            if (M::cmp($new, $c['net_amount']) > 0) throw ValidationException::one('amount', 'Receipt exceeds the outstanding amount (' . M::format(M::sub($c['net_amount'], $c['received_amount'])) . '). Record an adjustment first if the lender paid more.');
            DB::insert('commission_receipts', ['commission_id' => $id, 'amount' => $d['amount'], 'received_on' => $d['received_on'], 'reference' => $d['reference'], 'file_id' => $fileId, 'remarks' => $d['remarks'], 'recorded_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            $status = M::cmp($new, $c['net_amount']) === 0 ? 'received' : 'partially_received';
            DB::update('commissions', ['received_amount' => $new, 'status' => $status], 'id = ?', [$id]);
            if ($status === 'received') {
                $open = DB::value("SELECT COUNT(*) FROM commissions WHERE loan_application_id = ? AND direction = 'receivable' AND status NOT IN ('received','reversed','cancelled')", [$c['loan_application_id']]);
                if (!$open) LoanService::advanceTo((int) $c['loan_application_id'], 'commission_received', 'Lender commission fully received');
            }
            Audit::log('receipt', 'commissions', $id, null, $d);
        });
    }

    /**
     * Adjustment amounts are before TDS (they change the commission earned); TDS is recalculated on the
     * adjusted gross when the adjustment is approved. A reversal takes the adjusted gross to zero.
     */
    public static function requestAdjustment(int $id, string $type, string $amount, string $reason): int
    {
        [$aid, $c, $amount] = DB::transaction(function () use ($id, $type, $amount, $reason) {
            // Row lock: two clicks / two users cannot both create a pending adjustment.
            $c = DB::one('SELECT * FROM commissions WHERE id = ? FOR UPDATE', [$id]) ?? throw new \App\Core\HttpException(404);
            if (in_array($c['status'], ['reversed', 'cancelled'], true)) throw ValidationException::one('amount', 'This commission is already reversed / cancelled.');
            if ($c['status'] === 'in_payout') throw ValidationException::one('amount', 'Remove the commission from its pending payout (cancel the payout) before adjusting.');
            if (DB::value("SELECT COUNT(*) FROM commission_adjustments WHERE commission_id = ? AND status = 'pending'", [$id])) throw ValidationException::one('amount', 'An adjustment is already awaiting approval.');
            $adjustedGross = M::add($c['gross_amount'], $c['adjustments_total']);
            if ($type === 'reversal') $amount = M::sub('0', $adjustedGross);
            if (M::isZero($amount)) throw ValidationException::one('amount', 'Adjustment amount cannot be zero.');
            if (M::cmp(M::add($adjustedGross, $amount), 0) < 0 && $type !== 'clawback') throw ValidationException::one('amount', 'Use a clawback to take the commission below zero.');
            $aid = DB::insert('commission_adjustments', ['commission_id' => $id, 'type' => $type, 'amount' => $amount, 'reason' => $reason, 'status' => 'pending', 'created_by' => Auth::id()]);
            return [$aid, $c, $amount];
        });
        Notifier::toPermission('commissions.approve', 'approval_pending', 'Commission ' . $type . ' awaiting approval', $c['commission_no'] . ': ' . M::format($amount), '/commissions/' . $id);
        Audit::log('adjustment_request', 'commissions', $id, null, ['type' => $type, 'amount' => $amount, 'reason' => $reason]);
        return $aid;
    }

    public static function reviewAdjustment(int $adjId, bool $approve, ?string $remarks): void
    {
        DB::transaction(function () use ($adjId, $approve, $remarks) {
            $a = DB::one('SELECT * FROM commission_adjustments WHERE id = ? FOR UPDATE', [$adjId]) ?? throw new \App\Core\HttpException(404);
            if ($a['status'] !== 'pending') throw ValidationException::one('_', 'Already reviewed.');
            if ((int) $a['created_by'] === Auth::id() && !Auth::isSuper()) throw ValidationException::one('_', 'A different user must approve this adjustment.');
            $c = DB::one('SELECT * FROM commissions WHERE id = ? FOR UPDATE', [$a['commission_id']]);
            // The commission may have been put into a payout after the adjustment was requested; approving now
            // would let that payout pay the old amount.
            if ($approve && $c['status'] === 'in_payout') throw ValidationException::one('_', 'This commission is in a pending payout. Cancel that payout (or wait until it is paid) before approving the adjustment.');
            DB::update('commission_adjustments', ['status' => $approve ? 'approved' : 'rejected', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s')], 'id = ?', [$adjId]);
            if ($approve) {
                $adjTotal = M::add($c['adjustments_total'], $a['amount']);
                $adjustedGross = M::add($c['gross_amount'], $adjTotal);
                // TDS follows the adjusted gross (an upward adjustment is taxed like the original commission).
                $tds = $c['direction'] === 'payable' && M::cmp($adjustedGross, 0) > 0 ? M::pct($adjustedGross, $c['tds_percent']) : '0';
                $net = M::sub($adjustedGross, $tds);
                $status = $c['status'];
                if ($a['type'] === 'reversal') $status = M::isZero(self::paidOut((int) $c['id'])) ? 'reversed' : 'approved'; // paid reversals become a clawback in the next payout
                elseif ($c['direction'] === 'payable' && in_array($c['status'], ['paid'], true) && !M::isZero(M::sub($net, self::paidOut((int) $c['id'])))) $status = 'approved'; // outstanding delta goes to the next payout
                elseif ($c['direction'] === 'receivable' && in_array($c['status'], ['received', 'partially_received'], true)) $status = M::cmp($c['received_amount'], $net) >= 0 ? 'received' : 'partially_received';
                DB::update('commissions', ['adjustments_total' => $adjTotal, 'tds_amount' => $tds, 'net_amount' => $net, 'status' => $status], 'id = ?', [$c['id']]);
            }
            Audit::log($approve ? 'adjustment_approved' : 'adjustment_rejected', 'commissions', (int) $c['id'], null, ['adjustment' => $adjId, 'amount' => $a['amount'], 'remarks' => $remarks]);
        });
    }
}
