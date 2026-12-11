<?php
$name = trim($emp['first_name'] . ' ' . $emp['last_name']);
$h = (int) date('G');
echo page_header(($h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening')) . ', ' . $emp['first_name'], date('l, d F Y'),
    btn_link('My profile', '/me/profile', 'user-round') . btn_link('Apply leave', '/me/leave/apply', 'plane') . btn_link('Expense claim', '/expenses/create', 'receipt'));
?>
<div class="grid gap-5 lg:grid-cols-3">
  <a href="<?= e(url('/me/attendance')) ?>" class="kpi block bg-gradient-to-br from-brand-700 to-brand-500 text-white">
    <div class="text-xs font-semibold uppercase tracking-wide opacity-80">Today's attendance</div>
    <div class="mt-2 text-2xl font-bold"><?= $today && $today['check_in_at'] ? ($today['check_out_at'] ? 'Completed' : 'Checked in ' . e(fmt_time($today['check_in_at']))) : ($today && $today['status'] === 'leave' ? 'On leave' : 'Not checked in') ?></div>
    <div class="mt-3 inline-flex items-center gap-1 text-sm font-semibold"><?= icon('fingerprint') ?><?= $today && $today['check_in_at'] && !$today['check_out_at'] ? 'Check out' : 'Open attendance' ?><?= icon('arrow-right') ?></div>
  </a>
  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">Leave balance</h2><a class="link text-xs" href="<?= e(url('/me/leave')) ?>">All leave</a></div>
    <div class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-4"><?php foreach ($balances as $b): ?><div class="rounded-lg bg-ink-50 p-3 dark:bg-ink-800"><div class="text-xl font-bold"><?= e(rtrim(rtrim(number_format($b['available'], 2), '0'), '.') ?: '0') ?></div><div class="truncate text-xs text-ink-500"><?= e($b['name']) ?></div></div><?php endforeach; ?>
    <?php if (!$balances) echo '<p class="col-span-full text-sm text-ink-500">No paid leave types configured yet.</p>'; ?></div></div>

  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">My tasks</h2><a class="link text-xs" href="<?= e(url('/tasks?mine=1')) ?>">View all</a></div>
    <?= data_table($tasks, ['t' => ['Task', fn($t) => '<span class="font-medium">' . e($t['title']) . '</span>'], 'p' => ['Priority', fn($t) => priority_badge($t['priority'])], 'd' => ['Due', fn($t) => $t['due_at'] ? '<span class="' . ($t['due_at'] < now() ? 'text-red-600 font-semibold' : '') . '">' . e(fmt_datetime($t['due_at'])) . '</span>' : '—'], 's' => ['Status', fn($t) => badge($t['status'])]], fn($t) => '/tasks/' . $t['id'], 'mt', empty_state('No open tasks', 'You are all caught up.', 'list-checks')) ?></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Latest payslip</h2></div><div class="card-body">
    <?php if ($payslip): ?><div class="text-sm text-ink-500"><?= e(date('F Y', strtotime($payslip['month']))) ?></div><div class="mt-1 text-2xl font-bold"><?= e(money($payslip['net_pay'])) ?></div>
      <div class="mt-3 flex gap-2"><a class="btn-primary btn-sm" href="<?= e(url('/payroll/' . $payslip['id'] . '/payslip')) ?>"><?= icon('download') ?>PDF</a><a class="btn-secondary btn-sm" href="<?= e(url('/me/payslips')) ?>">All payslips</a></div>
    <?php else: ?><p class="text-sm text-ink-500">No payslips issued yet.</p><?php endif; ?></div></div>

  <?php if ($leads || $followups): ?>
  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">Follow-ups due today</h2><a class="link text-xs" href="<?= e(url('/follow-ups')) ?>">All follow-ups</a></div>
    <?= data_table($followups, ['w' => ['When', fn($f) => '<span class="' . ($f['scheduled_at'] < now() ? 'text-red-600 font-semibold' : '') . '">' . e(fmt_datetime($f['scheduled_at'])) . '</span>'], 'l' => ['Customer', fn($f) => e($f['lead_name'] ?? humanize($f['related_type']))], 'c' => ['Contact', fn($f) => $f['mobile'] ? '<a class="link" href="' . e(tel_link($f['mobile'])) . '">Call</a> · <a class="link" target="_blank" rel="noopener" href="' . e(whatsapp_link($f['mobile'])) . '">WhatsApp</a>' : '—'], 't' => ['Type', fn($f) => e(humanize($f['type']))]], null, 'fu', empty_state('Nothing due today', '', 'phone-call')) ?></div>
  <div class="card"><div class="card-header"><h2 class="card-title">My open leads</h2><a class="link text-xs" href="<?= e(url('/leads?mine=1')) ?>">All</a></div>
    <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($leads as $l): ?><li><a class="flex items-center justify-between gap-2 px-4 py-2.5 hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/leads/' . $l['id'])) ?>"><span class="min-w-0"><span class="block truncate text-sm font-medium"><?= e($l['name']) ?></span><span class="text-xs text-ink-500"><?= e($l['lead_code']) ?></span></span><?= stage_badge($l['stage'], $l['color']) ?></a></li><?php endforeach; ?>
    <?php if (!$leads) echo '<li>' . empty_state('No open leads', '', 'target') . '</li>'; ?></ul></div>
  <?php endif; ?>

  <?php if ($targets): ?>
  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">My targets</h2><a class="link text-xs" href="<?= e(url('/me/performance')) ?>">Performance</a></div><div class="card-body space-y-4">
    <?php foreach ($targets as $t): ?><div><div class="mb-1 flex justify-between text-sm"><span class="font-medium"><?= e($t['kpi']) ?></span><span><?= e($t['unit'] === 'amount' ? money_short($t['achieved']) . ' / ' . money_short($t['target_value']) : $t['achieved'] . ' / ' . (float) $t['target_value']) ?></span></div>
      <div class="h-2 rounded-full bg-ink-100 dark:bg-ink-800"><div class="h-2 rounded-full bg-brand-600" style="width:<?= min(100, $t['pct']) ?>%"></div></div></div><?php endforeach; ?>
  </div></div>
  <?php endif; ?>

  <div class="card"><div class="card-header"><h2 class="card-title">Announcements</h2><a class="link text-xs" href="<?= e(url('/news')) ?>">All</a></div>
    <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($announcements as $a): ?><li><a class="block px-4 py-3 hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/news/' . $a['id'])) ?>"><span class="block text-sm font-medium"><?= $a['is_pinned'] ? icon('pin', 'mr-1 inline h-3 w-3 text-accent-500') : '' ?><?= e($a['title']) ?></span><span class="text-xs text-ink-500"><?= e(time_ago($a['publish_at'])) ?></span></a></li><?php endforeach; ?>
    <?php if (!$announcements) echo '<li>' . empty_state('No announcements', '', 'megaphone') . '</li>'; ?></ul></div>

  <div class="card lg:col-span-3"><div class="card-body grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
    <?php foreach ([['Attendance', '/me/attendance', 'calendar-check'], ['Leave', '/me/leave', 'plane'], ['Payslips', '/me/payslips', 'file-text'], ['Documents', '/me/documents', 'folder'], ['Performance', '/me/performance', 'trending-up'], ['HR helpdesk', '/tickets', 'life-buoy'], ['Expenses', '/expenses?mine=1', 'receipt'], ['Policies', '/policies', 'book-open'], ['Profile', '/employees/' . $emp['id'], 'id-card']] as [$l, $u, $i]): ?>
      <a href="<?= e(url($u)) ?>" class="flex flex-col items-center gap-2 rounded-xl border border-ink-100 p-4 text-center text-sm font-medium hover:border-brand-300 hover:bg-brand-50/40 dark:border-ink-800 dark:hover:bg-ink-800"><?= icon($i, 'h-6 w-6 text-brand-600') ?><?= e($l) ?></a>
    <?php endforeach; ?></div></div>
</div>
