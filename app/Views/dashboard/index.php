<?php
$u = auth();
$h = (int) date('G');
$q = '?from=' . urlencode($d['from']) . '&to=' . urlencode($d['to']);
$presets = ['This month' => [date('Y-m-01'), date('Y-m-d')], 'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))], 'This FY' => [App\Core\Settings::financialYear()['start'], date('Y-m-d')], 'Last 90 days' => [date('Y-m-d', strtotime('-90 days')), date('Y-m-d')]];
echo page_header(($h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening')) . ', ' . explode(' ', $u['name'])[0], 'Live overview · ' . fmt_date($d['from']) . ' – ' . fmt_date($d['to']));
?>
<form method="get" class="card mb-5 flex flex-col gap-2 p-3 sm:flex-row sm:flex-wrap sm:items-center">
  <div class="flex flex-wrap gap-1.5"><?php foreach ($presets as $l => [$f, $t]): ?><a class="chip <?= $d['from'] === $f && $d['to'] === $t ? 'active' : '' ?>" href="?from=<?= e($f) ?>&to=<?= e($t) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
  <div class="flex items-center gap-1 sm:ml-auto"><input type="date" name="from" value="<?= e($d['from']) ?>" class="input sm:w-40" aria-label="From"><span class="text-ink-400">–</span><input type="date" name="to" value="<?= e($d['to']) ?>" class="input sm:w-40" aria-label="To"></div>
  <?php if (isset($d['hr'])): ?><select name="department_id" class="input sm:w-48" data-autosubmit aria-label="Department"><?= options($d['departments'], $d['dept'], 'All departments') ?></select><?php endif; ?>
  <button class="btn-secondary" type="submit"><?= icon('filter') ?>Apply</button>
</form>

<?php if ($d['setup']): $done = count(array_filter($d['setup'], fn($i) => $i[1])); ?>
<div class="card mb-5 overflow-hidden"><div class="card-header"><h2 class="card-title">Go-live checklist</h2><span class="text-sm text-ink-500"><?= $done ?> of <?= count($d['setup']) ?> done</span></div>
  <div class="h-1.5 bg-ink-100 dark:bg-ink-800"><div class="h-1.5 bg-gradient-to-r from-brand-600 to-brand-400" style="width:<?= round($done / count($d['setup']) * 100) ?>%"></div></div>
  <div class="grid gap-1 p-3 sm:grid-cols-2 lg:grid-cols-3"><?php foreach ($d['setup'] as [$l, $ok, $href]): ?>
    <a href="<?= e(url($href)) ?>" class="flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800 <?= $ok ? 'text-ink-400 line-through' : '' ?>"><?= icon($ok ? 'circle-check' : 'circle-dashed', 'h-4 w-4 ' . ($ok ? 'text-emerald-600' : 'text-brand-600')) ?><?= e($l) ?></a>
  <?php endforeach; ?></div></div>
<?php endif; ?>

<?php if (isset($d['leads']) || isset($d['loans'])): ?>
<h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-500">Sales & loans</h2>
<div class="mb-5 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
  <?php if (isset($d['leads'])): ?>
    <?= kpi_card('New leads', number_format((int) $d['leads']['total']), 'target', 'brand', (int) $d['leads']['fresh'] . ' unworked', '/leads' . $q) ?>
    <?= kpi_card('Conversion rate', $d['leads']['rate'] . '%', 'percent', 'violet', (int) $d['leads']['converted'] . ' converted') ?>
    <?= kpi_card('Follow-ups today', (string) (int) $d['fu']['today'], 'phone-call', 'sky', '', '/follow-ups') ?>
    <?= kpi_card('Overdue follow-ups', (string) (int) $d['fu']['overdue'], 'alarm-clock', 'red', '', '/follow-ups?tab=overdue') ?>
  <?php endif; ?>
  <?php if (isset($d['loans'])): ?>
    <?= kpi_card('Active applications', (string) (int) $d['loans']['active'], 'file-text', 'brand', (int) $d['loans']['at_bank'] . ' at lenders', '/loans?open=1') ?>
    <?= kpi_card('Pending documents', (string) (int) $d['loans']['docs'], 'folder-clock', 'amber', '', '/documents?status=pending') ?>
    <?= kpi_card('Sanctioned', (string) (int) $d['period']['sanctioned'], 'badge-check', 'sky', 'in period') ?>
    <?= kpi_card('Disbursed', (string) (int) $d['period']['disbursed'], 'banknote', 'green', money_short($d['period']['amount'])) ?>
    <?= kpi_card('Rejected', (string) (int) $d['period']['rejected'], 'circle-x', 'red', 'in period') ?>
    <?= kpi_card('Disbursement volume', money_short($d['period']['amount']), 'trending-up', 'green', 'customer loans, not revenue') ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (isset($d['fin'])): ?>
<h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-500">Finance</h2>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
  <?= kpi_card('Revenue (period)', money_short($d['fin']['revenue']), 'indian-rupee', 'green', 'commission + RTO', '/finance' . $q) ?>
  <?= kpi_card('Commission earned', money_short($d['fin']['earned']), 'badge-indian-rupee', 'brand') ?>
  <?= kpi_card('Receivable', money_short($d['fin']['receivable']), 'arrow-down-left', 'violet', 'from lenders', '/commissions?direction=receivable') ?>
  <?= kpi_card('Commission payable', money_short($d['fin']['payable']), 'arrow-up-right', 'amber', '', '/commissions?direction=payable') ?>
  <?= kpi_card('Pending payouts', money_short($d['fin']['pending_payouts']), 'wallet', 'red', '', '/payouts') ?>
</div>
<?php endif; ?>

<?php if (isset($d['hr'])): ?>
<h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-500">People · today</h2>
<div class="mb-5 grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7">
  <?= kpi_card('Employees', (string) (int) $d['hr']['total'], 'users', 'brand', (int) $d['hr']['probation'] . ' on probation/onboarding', '/employees') ?>
  <?= kpi_card('Active', (string) (int) $d['hr']['active'], 'user-check', 'green') ?>
  <?= kpi_card('Present', (string) (int) $d['att']['present'], 'calendar-check', 'green', '', '/attendance') ?>
  <?= kpi_card('Absent / not marked', (string) $d['att']['absent'], 'user-x', 'red', '', '/attendance') ?>
  <?= kpi_card('On leave', (string) (int) $d['att']['on_leave'], 'plane', 'sky', '', '/leave?status=approved') ?>
  <?= kpi_card('Late arrivals', (string) (int) $d['att']['late'], 'alarm-clock', 'amber', '', '/attendance') ?>
  <?= kpi_card('Pending approvals', (string) ($d['pendingLeave'] + $d['pendingCorr']), 'inbox', 'violet', $d['pendingLeave'] . ' leave · ' . $d['pendingCorr'] . ' corrections', '/leave') ?>
</div>
<?php endif; ?>

<div class="grid gap-5 xl:grid-cols-3">
  <?php if (isset($d['monthly'])): ?>
  <div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Monthly disbursements (12 months)</h2><a class="link text-xs" href="<?= e(url('/reports/loan-disbursement')) ?>">Report</a></div><div class="card-body">
    <?= chart(['type' => 'bar', 'format' => 'inr', 'labels' => array_map(fn($r) => date('M y', strtotime($r['m'] . '-01')), $d['monthly']), 'datasets' => [['label' => 'Disbursed', 'data' => array_map(fn($r) => (float) $r['v'], $d['monthly'])]], 'links' => array_map(fn($r) => url('/loans', ['date_from' => $r['m'] . '-01']), $d['monthly'])], 'h-72') ?></div></div>
  <?php endif; ?>
  <?php if (isset($d['funnel'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Lead pipeline</h2><a class="link text-xs" href="<?= e(url('/leads/board')) ?>">Board</a></div><div class="card-body">
    <?= chart(['type' => 'bar', 'horizontal' => true, 'labels' => array_column($d['funnel'], 'name'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($d['funnel'], 'n'))]], 'links' => array_map(fn($r) => url('/leads', ['stage_id' => $r['id']]), $d['funnel'])], 'h-72') ?></div></div>
  <?php endif; ?>
  <?php if (!empty($d['bankWise'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Lender-wise business</h2></div><div class="card-body"><?= chart(['type' => 'doughnut', 'format' => 'inr', 'labels' => array_column($d['bankWise'], 'name'), 'datasets' => [['label' => 'Disbursed', 'data' => array_map(fn($r) => (float) $r['v'], $d['bankWise'])]]]) ?></div></div>
  <?php endif; ?>
  <?php if (isset($d['sources'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Lead sources</h2><a class="link text-xs" href="<?= e(url('/reports/lead-sources' . $q)) ?>">Report</a></div><div class="card-body"><?= chart(['type' => 'bar', 'labels' => array_column($d['sources'], 'name'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($d['sources'], 'n'))], ['label' => 'Converted', 'data' => array_map('intval', array_column($d['sources'], 'conv'))]]]) ?></div></div>
  <?php endif; ?>
  <?php if (!empty($d['branchWise'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Branch-wise disbursement</h2></div><?= data_table($d['branchWise'], ['b' => ['Branch', fn($r) => e($r['name'])], 'n' => ['Cases', fn($r) => (int) $r['n']], 'v' => ['Amount', fn($r) => '<strong>' . e(money_short($r['v'])) . '</strong>']]) ?></div>
  <?php endif; ?>
  <?php if (!empty($d['partnerWise'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Top DSA & dealer partners</h2></div><?= data_table($d['partnerWise'], ['p' => ['Partner', fn($r) => e($r['name']) . ' ' . badge('info', $r['kind'])], 'n' => ['Cases', fn($r) => (int) $r['n']], 'v' => ['Amount', fn($r) => e(money_short($r['v']))]]) ?></div>
  <?php endif; ?>
  <?php if (!empty($d['leaders'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Top performers</h2><a class="link text-xs" href="<?= e(url('/performance' . $q)) ?>">Leaderboard</a></div>
    <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($d['leaders'] as $i => $l): ?><li class="flex items-center gap-3 px-4 py-2.5"><span class="grid h-7 w-7 place-items-center rounded-full <?= $i < 3 ? 'bg-amber-100 text-amber-800' : 'bg-ink-100 text-ink-600' ?> text-xs font-bold"><?= $i + 1 ?></span><span class="flex-1 text-sm font-medium"><?= e($l['name']) ?></span><span class="text-sm font-semibold"><?= e(money_short($l['amount'])) ?></span></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <?php if (isset($d['deptDist'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Headcount by department</h2></div><div class="card-body"><?= chart(['type' => 'doughnut', 'labels' => array_column($d['deptDist'], 'name'), 'datasets' => [['label' => 'Employees', 'data' => array_map('intval', array_column($d['deptDist'], 'n'))]]]) ?></div></div>
  <?php endif; ?>
  <?php if (!empty($d['payroll'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Monthly payroll cost</h2></div><div class="card-body"><?= chart(['type' => 'line', 'format' => 'inr', 'labels' => array_map(fn($r) => date('M y', strtotime($r['month'])), $d['payroll']), 'datasets' => [['label' => 'Payroll cost', 'data' => array_map(fn($r) => (float) $r['cost'], $d['payroll'])]]]) ?></div></div>
  <?php endif; ?>
  <?php if (isset($d['birthdays'])): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Celebrations (next 30 days)</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800">
    <?php foreach ($d['birthdays'] as $b): ?><li class="flex items-center gap-3 px-4 py-2.5 text-sm"><?= icon('cake', 'h-4 w-4 text-accent-500') ?><a class="flex-1 hover:underline" href="<?= e(url('/employees/' . $b['id'])) ?>"><?= e(trim($b['first_name'] . ' ' . $b['last_name'])) ?></a><span class="text-xs text-ink-500"><?= e(date('d M', strtotime($b['dob']))) ?></span></li><?php endforeach; ?>
    <?php foreach ($d['anniversaries'] as $b): ?><li class="flex items-center gap-3 px-4 py-2.5 text-sm"><?= icon('award', 'h-4 w-4 text-brand-600') ?><a class="flex-1 hover:underline" href="<?= e(url('/employees/' . $b['id'])) ?>"><?= e(trim($b['first_name'] . ' ' . $b['last_name'])) ?></a><span class="text-xs text-ink-500">Work anniversary · <?= e(date('d M', strtotime($b['joining_date']))) ?></span></li><?php endforeach; ?>
    <?php if (!$d['birthdays'] && !$d['anniversaries']) echo '<li>' . empty_state('No upcoming celebrations', '', 'party-popper') . '</li>'; ?></ul></div>
  <?php endif; ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Announcements</h2><a class="link text-xs" href="<?= e(url('/news')) ?>">All</a></div><ul class="divide-y divide-ink-100 dark:divide-ink-800">
    <?php foreach ($d['announcements'] as $a): ?><li><a class="block px-4 py-3 hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/news/' . $a['id'])) ?>"><span class="block text-sm font-medium"><?= e($a['title']) ?></span><span class="text-xs text-ink-500"><?= e(time_ago($a['publish_at'])) ?></span></a></li><?php endforeach; ?>
    <?php if (!$d['announcements']) echo '<li>' . empty_state('No announcements', '', 'megaphone') . '</li>'; ?></ul></div>
  <?php if ($d['recent']): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Recently viewed</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800">
    <?php foreach ($d['recent'] as $r): ?><li><a class="flex items-center justify-between px-4 py-2.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url($r['url'])) ?>"><span class="truncate"><?= e($r['label']) ?></span><span class="text-xs text-ink-400"><?= e(time_ago($r['viewed_at'])) ?></span></a></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
</div>
