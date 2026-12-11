<?php
declare(strict_types=1);

/* Reusable UI components (server-rendered). All output is escaped. */

function page_header(string $title, string $subtitle = '', string $actions = ''): string
{
    return '<div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between"><div class="min-w-0"><h1 class="page-title">' . e($title) . '</h1>'
        . ($subtitle !== '' ? '<p class="mt-1 text-sm text-ink-500">' . e($subtitle) . '</p>' : '') . '</div>'
        . ($actions !== '' ? '<div class="flex flex-wrap items-center gap-2">' . $actions . '</div>' : '') . '</div>';
}

function empty_state(string $title, string $text = '', string $icon = 'inbox', string $action = ''): string
{
    return '<div class="empty-state"><div class="empty-icon">' . icon($icon, 'h-6 w-6') . '</div><h3 class="text-sm font-semibold">' . e($title) . '</h3>'
        . ($text !== '' ? '<p class="mt-1 max-w-sm text-sm text-ink-500">' . e($text) . '</p>' : '') . ($action !== '' ? '<div class="mt-4">' . $action . '</div>' : '') . '</div>';
}

function btn_link(string $label, string $href, string $icon = '', string $class = 'btn-secondary', array $attrs = []): string
{
    $a = '';
    foreach ($attrs as $k => $v) $a .= ' ' . e($k) . '="' . e($v) . '"';
    return '<a href="' . e(url($href)) . '" class="' . e($class) . '"' . $a . '>' . ($icon ? icon($icon) : '') . '<span>' . e($label) . '</span></a>';
}

/** A POST action button (own small form) with optional confirmation. */
function post_button(string $label, string $action, string $class = 'btn-secondary', string $icon = '', array $opts = []): string
{
    $hidden = '';
    foreach ($opts['fields'] ?? [] as $k => $v) $hidden .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    $c = '';
    if (!empty($opts['confirm'])) {
        $c .= ' data-confirm="' . e($opts['confirm']) . '"';
        if (!empty($opts['danger'])) $c .= ' data-confirm-danger';
        if (!empty($opts['input'])) $c .= ' data-confirm-input="' . e($opts['input']) . '" data-confirm-input-label="' . e($opts['input_label'] ?? 'Reason') . '"' . (!empty($opts['required']) ? ' data-confirm-required' : '');
    }
    $ajax = !empty($opts['ajax']) ? ' data-ajax data-on-success="reload"' : '';
    return '<form method="post" action="' . e(url($action)) . '" class="inline"' . $ajax . '>' . csrf_field() . $hidden
        . '<button type="submit" class="' . e($class) . '"' . $c . '>' . ($icon ? icon($icon) : '') . '<span>' . e($label) . '</span></button></form>';
}

function kpi_card(string $label, string $value, string $icon, string $tone = 'brand', string $sub = '', string $href = ''): string
{
    $tones = ['brand' => 'bg-brand-50 text-brand-600 dark:bg-brand-500/10', 'green' => 'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10',
        'amber' => 'bg-amber-50 text-amber-600 dark:bg-amber-500/10', 'red' => 'bg-red-50 text-red-600 dark:bg-red-500/10',
        'violet' => 'bg-violet-50 text-violet-600 dark:bg-violet-500/10', 'sky' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/10'];
    $inner = '<div class="kpi-icon ' . ($tones[$tone] ?? $tones['brand']) . '">' . icon($icon, 'h-[1.1rem] w-[1.1rem]') . '</div>'
        . '<div class="kpi-label pr-10">' . e($label) . '</div><div class="kpi-value">' . e($value) . '</div>'
        . ($sub !== '' ? '<div class="mt-1 text-xs text-ink-500">' . e($sub) . '</div>' : '');
    return $href !== '' ? '<a href="' . e(url($href)) . '" class="kpi block">' . $inner . '</a>' : '<div class="kpi">' . $inner . '</div>';
}

/** Chart canvas; config is JSON in a data attribute (no inline script). */
function chart(array $cfg, string $height = 'h-64'): string
{
    return '<div class="relative ' . e($height) . '"><canvas data-chart="' . e(json_encode($cfg, JSON_UNESCAPED_UNICODE)) . '"></canvas></div>';
}

function pagination(int $total, int $page, int $per): string
{
    $pages = (int) max(1, ceil($total / $per));
    $from = $total ? ($page - 1) * $per + 1 : 0;
    $to = min($total, $page * $per);
    $html = '<div class="flex flex-col items-center justify-between gap-3 border-t border-ink-100 px-4 py-3 text-sm sm:flex-row dark:border-ink-800"><span class="text-ink-500">Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . '</span>';
    if ($pages > 1) {
        $html .= '<div class="flex items-center gap-1">';
        $html .= $page > 1 ? '<a class="btn-secondary btn-sm" href="' . e(App\Core\Request::queryWith(['page' => $page - 1])) . '">' . icon('chevron-left') . '<span class="sr-only">Previous</span></a>' : '';
        $start = max(1, $page - 2);
        $end = min($pages, $page + 2);
        for ($i = $start; $i <= $end; $i++) {
            $html .= '<a class="btn-sm ' . ($i === $page ? 'btn-primary' : 'btn-ghost') . '" href="' . e(App\Core\Request::queryWith(['page' => $i])) . '">' . $i . '</a>';
        }
        $html .= $page < $pages ? '<a class="btn-secondary btn-sm" href="' . e(App\Core\Request::queryWith(['page' => $page + 1])) . '">' . icon('chevron-right') . '<span class="sr-only">Next</span></a>' : '';
        $html .= '</div>';
    }
    return $html . '</div>';
}

function sort_link(string $col, string $label): string
{
    $cur = (string) ($_GET['sort'] ?? '');
    $next = $cur === $col ? '-' . $col : $col;
    $arrow = $cur === $col ? ' ↑' : ($cur === '-' . $col ? ' ↓' : '');
    return '<a href="' . e(App\Core\Request::queryWith(['sort' => $next, 'page' => null])) . '" class="hover:text-ink-800">' . e($label) . $arrow . '</a>';
}

/**
 * Renders one form control.
 * $f: label, type, required, options, help, col, placeholder, attrs
 */
function form_field(string $name, array $f, mixed $value = null, array $options = []): string
{
    $type = $f['type'] ?? 'text';
    $label = $f['label'] ?? humanize($name);
    $req = !empty($f['required']);
    $id = 'f_' . preg_replace('/\W/', '_', $name);
    $value = old($name, $value);
    $col = ($f['col'] ?? 'half') === 'full' || $type === 'textarea' ? 'sm:col-span-2' : '';
    $attrs = ($req ? ' required' : '') . (!empty($f['placeholder']) ? ' placeholder="' . e($f['placeholder']) . '"' : '');
    foreach ($f['attrs'] ?? [] as $k => $v) $attrs .= ' ' . e($k) . '="' . e($v) . '"';
    $showWhen = !empty($f['show_when']) ? ' data-show-when="' . e($f['show_when']) . '"' : '';
    $html = '<div class="' . $col . '"' . $showWhen . '>';
    if ($type === 'bool') {
        $html .= '<input type="hidden" name="' . e($name) . '" value="0"><label class="mt-6 flex items-center gap-2.5 text-sm font-medium"><input type="checkbox" class="checkbox" id="' . $id . '" name="' . e($name) . '" value="1"' . checked($value) . '>' . e($label) . '</label>';
    } else {
        $html .= '<label class="label" for="' . $id . '">' . e($label) . ($req ? ' <span class="text-red-500">*</span>' : '') . '</label>';
        $html .= match ($type) {
            'textarea' => '<textarea class="input" id="' . $id . '" name="' . e($name) . '" rows="' . (int) ($f['rows'] ?? 3) . '"' . $attrs . '>' . e($value) . '</textarea>',
            'select', 'relation' => '<select class="input" id="' . $id . '" name="' . e($name) . '"' . $attrs . '>' . options($options ?: ($f['options'] ?? []), $value, $f['placeholder_option'] ?? 'Select…') . '</select>',
            'file' => '<input type="file" class="input file:mr-3 file:rounded-md file:border-0 file:bg-brand-50 file:px-3 file:py-1 file:text-sm file:font-semibold file:text-brand-700" id="' . $id . '" name="' . e($name) . '" accept="' . e($f['accept'] ?? '.pdf,.jpg,.jpeg,.png,.webp') . '"' . $attrs . '>',
            'secret' => '<input type="text" autocomplete="off" class="input" id="' . $id . '" name="' . e($name) . '" value=""' . $attrs . ' placeholder="' . e($value ? 'Stored securely (••••' . $value . ') — leave blank to keep' : '') . '">',
            default => '<input class="input" id="' . $id . '" name="' . e($name) . '" value="' . e(is_string($value) && $type === 'datetime' ? str_replace(' ', 'T', substr($value, 0, 16)) : $value) . '" type="' . e(match ($type) {
                'email' => 'email', 'mobile', 'phone' => 'tel', 'number', 'int', 'money', 'decimal', 'year' => 'text', 'date' => 'date', 'time' => 'time', 'datetime' => 'datetime-local', 'password' => 'password', 'color' => 'text', default => 'text' }) . '"'
                . (in_array($type, ['number', 'int', 'money', 'decimal', 'year'], true) ? ' inputmode="decimal"' : '') . ($type === 'mobile' ? ' inputmode="numeric" maxlength="13"' : '') . $attrs . '>',
        };
    }
    if (!empty($f['help'])) $html .= '<p class="help">' . e($f['help']) . '</p>';
    return $html . field_error($name) . '</div>';
}

function avatar(string $name, string $size = 'h-9 w-9'): string
{
    return '<span class="grid ' . e($size) . ' shrink-0 place-items-center rounded-full bg-gradient-to-br from-brand-500 to-brand-700 text-xs font-bold text-white">' . e(initials($name)) . '</span>';
}

function stage_badge(?string $name, ?string $color): string
{
    $c = $color ?: 'slate';
    return '<span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full border px-2 py-0.5 text-[0.7rem] font-semibold border-' . e($c) . '-200 bg-' . e($c) . '-50 text-' . e($c) . '-700 dark:bg-' . e($c) . '-500/10 dark:text-' . e($c) . '-300"><span class="h-1.5 w-1.5 rounded-full bg-' . e($c) . '-500"></span>' . e($name ?? '—') . '</span>';
}

/** Responsive list: table on md+, stacked cards on mobile. $cols = [key => [label, renderer(row): html]] */
function data_table(array $rows, array $cols, ?callable $href = null, string $id = 'tbl', string $empty = ''): string
{
    if (!$rows) return $empty !== '' ? $empty : empty_state('Nothing here yet', 'Records will appear here once they are created.');
    $h = '<div class="hidden md:block table-wrap"><table class="table" id="' . e($id) . '"><thead><tr>';
    foreach ($cols as $k => [$label]) $h .= '<th data-col="' . e($k) . '">' . $label . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $link = $href ? $href($r) : null;
        $h .= '<tr' . ($link ? ' data-href="' . e(url($link)) . '" class="cursor-pointer"' : '') . '>';
        foreach ($cols as $k => [, $fn]) $h .= '<td data-col="' . e($k) . '">' . $fn($r) . '</td>';
        $h .= '</tr>';
    }
    $h .= '</tbody></table></div><div class="space-y-2 p-3 md:hidden">';
    foreach ($rows as $r) {
        $link = $href ? $href($r) : null;
        $first = true;
        $h .= $link ? '<a class="m-card" href="' . e(url($link)) . '">' : '<div class="m-card">';
        foreach ($cols as $k => [$label, $fn]) {
            if ($first) { $h .= '<div class="mb-2 font-semibold text-ink-900 dark:text-white">' . $fn($r) . '</div>'; $first = false; continue; }
            $h .= '<div class="m-row py-0.5"><span class="text-ink-500">' . strip_tags($label) . '</span><span class="text-right">' . $fn($r) . '</span></div>';
        }
        $h .= $link ? '</a>' : '</div>';
    }
    return $h . '</div>';
}

function export_menu(string $baseUrl): string
{
    $q = $_GET;
    unset($q['page']);
    $mk = fn($f) => url($baseUrl, $q + ['format' => $f]);
    return '<div class="relative" data-dropdown><button class="btn-secondary" data-dropdown-toggle type="button">' . icon('download') . '<span>Export</span></button><div class="dropdown hidden" data-dropdown-menu>'
        . '<a class="dropdown-item" href="' . e($mk('xlsx')) . '">' . icon('file-spreadsheet', 'h-4 w-4 text-emerald-600') . 'Excel (.xlsx)</a>'
        . '<a class="dropdown-item" href="' . e($mk('csv')) . '">' . icon('file-text', 'h-4 w-4 text-ink-400') . 'CSV</a>'
        . '<a class="dropdown-item" href="' . e($mk('pdf')) . '">' . icon('file', 'h-4 w-4 text-red-500') . 'PDF</a></div></div>';
}
