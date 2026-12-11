<?php
echo page_header('Organisation chart', 'Reporting hierarchy for employees you can access.');
$render = function (int $parent, int $depth) use (&$render, $children): string {
    if (empty($children[$parent])) return '';
    $h = '<ul class="' . ($depth ? 'ml-5 border-l border-ink-200 pl-4 dark:border-ink-700' : '') . ' space-y-2">';
    foreach ($children[$parent] as $c) {
        $n = trim($c['first_name'] . ' ' . $c['last_name']);
        $h .= '<li><a href="' . e(url('/employees/' . $c['id'])) . '" class="inline-flex items-center gap-3 rounded-xl border border-ink-100 bg-white px-3 py-2 shadow-card hover:border-brand-300 dark:border-ink-800 dark:bg-ink-900">'
            . avatar($n, 'h-8 w-8') . '<span><span class="block text-sm font-semibold">' . e($n) . '</span><span class="block text-xs text-ink-500">' . e(($c['designation'] ?? '—') . ' · ' . ($c['branch'] ?? '')) . '</span></span>'
            . (!empty($children[$c['id']]) ? '<span class="badge badge-gray">' . count($children[$c['id']]) . '</span>' : '') . '</a>' . $render((int) $c['id'], $depth + 1) . '</li>';
    }
    return $h . '</ul>';
};
?>
<div class="card"><div class="card-body overflow-x-auto"><?= $render(0, 0) ?: empty_state('No employees yet', '', 'network') ?></div></div>
