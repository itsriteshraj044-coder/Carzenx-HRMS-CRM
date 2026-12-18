<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\View;

/** Shared helpers for custom controllers. */
abstract class Controller
{
    protected function form(string $title, string $action, array $fields, array $values = [], array $opts = []): never
    {
        $partial = Request::int('partial') === 1;
        $html = View::render('generic/form', ['title' => $title, 'action' => $action, 'fields' => $fields, 'values' => $values, 'partial' => $partial] + $opts, $partial ? null : 'layouts/app');
        echo $html;
        exit;
    }

    protected function list(string $title, string $body, array $opts = []): never
    {
        View::show('generic/list', ['title' => $title, 'body' => $body] + $opts);
    }

    protected function paginate(string $selectSql, string $fromSql, array $params, string $order, int $per = 25): array
    {
        $page = max(1, Request::int('page', 1));
        $total = (int) DB::value('SELECT COUNT(*) ' . $fromSql, $params);
        $rows = DB::all($selectSql . ' ' . $fromSql . ' ORDER BY ' . $order . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $params);
        return [$rows, $total, $page, $per];
    }

    /** Blocks a (non-super) user from approving or changing pay/attendance/leave records of their own employee profile. */
    protected function denySelf(int $employeeId, string $field, string $what): void
    {
        if (!Auth::isSuper() && Auth::employeeId() !== null && Auth::employeeId() === $employeeId) {
            throw \App\Core\ValidationException::one($field, "You cannot {$what} for yourself. Another authorised user must do it.");
        }
    }

    protected function requireAny(string ...$perms): void
    {
        foreach ($perms as $p) if (Auth::can($p)) return;
        throw new HttpException(403);
    }

    /** Builds a filter <select>. */
    protected function select(string $name, array $opts, string $placeholder): string
    {
        return '<select name="' . e($name) . '" class="input sm:w-48" data-autosubmit aria-label="' . e($placeholder) . '">' . options($opts, Request::str($name), $placeholder) . '</select>';
    }

    protected function search(string $placeholder = 'Search…'): string
    {
        return '<div class="relative sm:w-72"><span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-ink-400">' . icon('search') . '</span><input type="search" name="q" value="' . e(Request::str('q')) . '" placeholder="' . e($placeholder) . '" class="input pl-9" aria-label="Search"></div>';
    }

    protected function dateRange(string $name = 'date', string $label = 'Date'): string
    {
        return '<div class="flex items-center gap-1"><input type="date" name="' . $name . '_from" value="' . e(Request::str($name . '_from')) . '" class="input sm:w-40" aria-label="' . e($label) . ' from"><span class="text-ink-400">–</span><input type="date" name="' . $name . '_to" value="' . e(Request::str($name . '_to')) . '" class="input sm:w-40" aria-label="' . e($label) . ' to"></div>';
    }

    protected function like(string $q): string
    {
        return '%' . addcslashes($q, '%_\\') . '%';
    }

    protected function tabLinks(array $tabs, string $current): string
    {
        $h = '';
        foreach ($tabs as $key => [$label, $href]) $h .= '<a class="tab ' . ($key === $current ? 'active' : '') . '" href="' . e(url($href)) . '">' . e($label) . '</a>';
        return $h;
    }
}
