<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Record-level data isolation. Builds a WHERE fragment for the current user based on the
 * role data scope (own / team / branch / company) or partner portal (dsa / dealer).
 *
 * $cfg keys:
 *   branch   => column holding branch_id
 *   owners   => columns holding user ids that "own" the row
 *   employee => column holding an employee id (rows belonging to an employee)
 *   dsa      => column holding dsa_partner_id     dealer => column holding dealer_id
 */
final class Scope
{
    private static ?array $team = null;

    public static function where(string $alias, array $cfg): array
    {
        $u = Auth::user();
        if (!$u) return ['1=0', []];
        $a = $alias !== '' ? DB::ident($alias) . '.' : '';
        $col = static fn(string $c) => $a . DB::ident($c);

        if ($u['portal'] === 'dsa' || $u['portal'] === 'dealer') {
            $key = $u['portal'];
            $pid = $key === 'dsa' ? (int) $u['dsa_partner_id'] : (int) $u['dealer_id'];
            if (empty($cfg[$key]) || $pid <= 0) return ['1=0', []];
            return [$col($cfg[$key]) . ' = ?', [$pid]];
        }

        $scope = $u['data_scope'];
        $parts = [];
        $params = [];

        if ($scope === 'company') {
            $filter = (int) Session::get('branch_filter', 0);
            if ($filter > 0 && !empty($cfg['branch'])) return [$col($cfg['branch']) . ' = ?', [$filter]];
            if ($filter > 0 && !empty($cfg['employee'])) return [$col($cfg['employee']) . ' IN (SELECT id FROM employees WHERE branch_id = ?)', [$filter]];
            return ['1=1', []];
        }

        if ($scope === 'branch') {
            $branches = $u['branch_ids'] ?: [0];
            $filter = (int) Session::get('branch_filter', 0);
            if ($filter > 0 && in_array($filter, $branches, true)) $branches = [$filter];
            if (!empty($cfg['branch'])) {
                $parts[] = $col($cfg['branch']) . ' IN (' . DB::in($branches) . ')';
                array_push($params, ...$branches);
            } elseif (!empty($cfg['employee'])) {
                $parts[] = $col($cfg['employee']) . ' IN (SELECT id FROM employees WHERE branch_id IN (' . DB::in($branches) . '))';
                array_push($params, ...$branches);
            }
        }

        // own + team (and branch users always see rows they own even if outside their branch)
        $userIds = $scope === 'team' ? self::teamUserIds() : [(int) $u['id']];
        foreach ($cfg['owners'] ?? [] as $o) {
            $parts[] = $col($o) . ' IN (' . DB::in($userIds) . ')';
            array_push($params, ...$userIds);
        }
        if (!empty($cfg['employee'])) {
            $empIds = $scope === 'team' ? self::teamEmployeeIds() : array_filter([(int) $u['employee_id']]);
            if ($empIds) {
                $parts[] = $col($cfg['employee']) . ' IN (' . DB::in($empIds) . ')';
                array_push($params, ...$empIds);
            }
        }
        if (!$parts) return ['1=0', []];
        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /** Throws 404 unless the record is inside the user's scope (avoids leaking existence). */
    public static function assert(string $table, int $id, array $cfg): array
    {
        [$w, $p] = self::where('t', $cfg);
        $row = DB::one('SELECT t.* FROM ' . DB::ident($table) . ' t WHERE t.id = ? AND ' . $w, [$id, ...$p]);
        if (!$row) throw new HttpException(404);
        return $row;
    }

    /** Employee ids reporting (directly or indirectly) to the current user, including self. */
    public static function teamEmployeeIds(): array
    {
        self::buildTeam();
        return self::$team['emp'];
    }

    public static function teamUserIds(): array
    {
        self::buildTeam();
        return self::$team['users'];
    }

    private static function buildTeam(): void
    {
        if (self::$team !== null) return;
        $me = Auth::employeeId();
        $uid = (int) Auth::id();
        if (!$me) { self::$team = ['emp' => [], 'users' => [$uid]]; return; }
        $rows = DB::all('SELECT id, reporting_manager_id, user_id FROM employees WHERE deleted_at IS NULL');
        $children = [];
        $userOf = [];
        foreach ($rows as $r) {
            $children[(int) $r['reporting_manager_id']][] = (int) $r['id'];
            $userOf[(int) $r['id']] = $r['user_id'] ? (int) $r['user_id'] : null;
        }
        $emp = [$me];
        $queue = [$me];
        $seen = [$me => true];
        while ($queue) {
            $cur = array_shift($queue);
            foreach ($children[$cur] ?? [] as $c) {
                if (isset($seen[$c])) continue;
                $seen[$c] = true;
                $emp[] = $c;
                $queue[] = $c;
            }
        }
        $users = array_values(array_unique(array_filter(array_map(fn($e) => $userOf[$e] ?? null, $emp))));
        if (!in_array($uid, $users, true)) $users[] = $uid;
        self::$team = ['emp' => $emp, 'users' => $users];
    }

    public static function reset(): void
    {
        self::$team = null;
    }

    /** Branch ids the user may pick in forms / filters. */
    public static function allowedBranches(): array
    {
        $u = Auth::user();
        if (!$u) return [];
        if ($u['data_scope'] === 'company') return DB::pairs('SELECT id, name FROM branches WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name');
        if (!$u['branch_ids']) return [];
        return DB::pairs('SELECT id, name FROM branches WHERE deleted_at IS NULL AND id IN (' . DB::in($u['branch_ids']) . ') ORDER BY name', $u['branch_ids']);
    }

    /** Employees visible to the current user (for assignment dropdowns). Returns [user_id => name]. */
    public static function assignableUsers(?int $branchId = null): array
    {
        [$w, $p] = self::where('e', ['branch' => 'branch_id', 'employee' => 'id']);
        $sql = "SELECT u.id, CONCAT(e.first_name, ' ', COALESCE(e.last_name, ''), ' (', e.employee_code, ')') FROM employees e
                JOIN users u ON u.id = e.user_id AND u.status = 'active' AND u.deleted_at IS NULL
                WHERE e.deleted_at IS NULL AND e.status NOT IN ('resigned','terminated','exited','inactive') AND {$w}";
        if ($branchId) { $sql .= ' AND e.branch_id = ?'; $p[] = $branchId; }
        return DB::pairs($sql . ' ORDER BY e.first_name', $p);
    }
}
