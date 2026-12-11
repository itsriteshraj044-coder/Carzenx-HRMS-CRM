<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Request;

final class Nav
{
    /** Navigation filtered to what the current user may access. */
    public static function sections(): array
    {
        $out = [];
        foreach (Config::get('navigation', []) as $section => $items) {
            $visible = [];
            foreach ($items as $it) {
                [$label, $url, $icon, $perm] = $it;
                if (!empty($it['self']) && !Auth::employeeId() && !Auth::isSuper()) continue;
                if ($perm !== null) {
                    $ok = false;
                    foreach ((array) $perm as $p) if (Auth::can($p)) { $ok = true; break; }
                    if (!$ok) continue;
                }
                $visible[] = ['label' => $label, 'url' => $url, 'icon' => $icon];
            }
            if ($visible) $out[$section] = $visible;
        }
        return $out;
    }

    public static function isActive(string $url): bool
    {
        $p = Request::path();
        return $p === $url || ($url !== '/dashboard' && str_starts_with($p, rtrim($url, '/') . '/'));
    }

    public static function partner(): array
    {
        $base = Auth::portal() === 'dsa' ? '/partner/dsa' : '/partner/dealer';
        return [
            ['label' => 'Overview', 'url' => $base, 'icon' => 'layout-dashboard'],
            ['label' => 'Submit Lead', 'url' => '/partner/leads/create', 'icon' => 'plus-circle'],
            ['label' => 'My Leads', 'url' => '/partner/leads', 'icon' => 'target'],
            ['label' => 'Applications', 'url' => '/partner/applications', 'icon' => 'file-text'],
            ['label' => 'Commissions', 'url' => '/partner/commissions', 'icon' => 'badge-indian-rupee'],
            ['label' => 'Payouts', 'url' => '/partner/payouts', 'icon' => 'wallet'],
            ['label' => 'Profile', 'url' => '/partner/profile', 'icon' => 'user-round'],
        ];
    }

    /** Items for the mobile bottom bar (max 5). */
    public static function mobile(): array
    {
        if (Auth::portal() !== 'staff') {
            return array_slice(self::partner(), 0, 5);
        }
        $items = [['label' => 'Home', 'url' => '/dashboard', 'icon' => 'house']];
        if (Auth::can('leads.view')) $items[] = ['label' => 'Leads', 'url' => '/leads', 'icon' => 'target'];
        if (Auth::employeeId()) $items[] = ['label' => 'Attendance', 'url' => '/me/attendance', 'icon' => 'fingerprint'];
        if (Auth::can('followups.view')) $items[] = ['label' => 'Follow-ups', 'url' => '/follow-ups', 'icon' => 'phone-call'];
        if (Auth::can('tasks.view')) $items[] = ['label' => 'Tasks', 'url' => '/tasks', 'icon' => 'list-checks'];
        return array_slice($items, 0, 5);
    }

    public static function quickCreate(): array
    {
        $q = [];
        if (Auth::can('leads.create')) $q[] = ['New lead', '/leads/create', 'target'];
        if (Auth::can('loans.create')) $q[] = ['New loan application', '/loans/create', 'file-plus'];
        if (Auth::can('followups.create')) $q[] = ['Schedule follow-up', '/follow-ups/create', 'phone-call'];
        if (Auth::can('tasks.create')) $q[] = ['New task', '/tasks/create', 'list-plus'];
        if (Auth::can('employees.create')) $q[] = ['New employee', '/employees/create', 'user-plus'];
        if (Auth::can('expenses.create')) $q[] = ['Expense claim', '/expenses/create', 'receipt'];
        if (Auth::employeeId()) $q[] = ['Apply for leave', '/me/leave/apply', 'plane'];
        return $q;
    }
}
