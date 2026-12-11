<?php
$q = '?from=' . urlencode($from) . '&to=' . urlencode($to);
echo page_header('Finance dashboard', fmt_date($from) . ' – ' . fmt_date($to) . ' · management view (not statutory accounts)',
    (can('finance.reconcile') ? btn_link('Reconciliation', '/finance/reconciliation' . $q, 'scale') : '') . btn_link('Statement (PDF)', '/finance/statement' . $q . '&format=pdf', 'file-down') . btn_link('Excel', '/finance/statement' . $q . '&format=xlsx', 'file-spreadsheet'));
?>
<form class="card mb-5 flex flex-wrap items-end gap-2 p-3"><div><label class="label" for="ff">From</label><input id="ff" type="date" class="input" name="from" value="<?= e($from) ?>"></div><div><label class="label" for="ft">To</label><input id="ft" type="date" class="input" name="to" value="<?= e($to) ?>"></div><button class="btn-secondary" type="submit">Apply</button></form>
<div class="mb-3 rounded-xl border border-brand-100 bg-brand-50/60 p-3 text-xs text-ink-700 dark:border-brand-500/20 dark:bg-brand-500/5 dark:text-ink-300">
  <strong>Disbursement volume</strong> is the total of customers' loans funded by lenders — it is <strong>not</strong> Carzenx revenue. Revenue = lender commissions earned + RTO service charges.</div>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
  <?= kpi_card('Disbursement volume', money_short($s['volume']), 'banknote', 'sky', $s['cases'] . ' loans · not revenue') ?>
  <?= kpi_card('Revenue', money_short($s['revenue']), 'trending-up', 'green', 'Commission ' . money_short($s['comm_earned']) . ' + RTO ' . money_short($s['rto_revenue'])) ?>
  <?= kpi_card('Costs', money_short($s['costs']), 'trending-down', 'amber', 'Payouts, incentives, payroll, expenses') ?>
  <?= kpi_card('Est. operating profit', money_short($s['profit']), 'piggy-bank', App\Core\Money::cmp($s['profit'], 0) >= 0 ? 'green' : 'red') ?>
</div>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
  <?= kpi_card('Commission received', money_short($s['comm_received']), 'wallet', 'green') ?><?= kpi_card('Receivable outstanding', money_short($s['receivable_outstanding']), 'arrow-down-left', 'violet', '', '/commissions?direction=receivable') ?>
  <?= kpi_card('Payables outstanding', money_short($s['payables_outstanding']), 'arrow-up-right', 'red', '', '/payouts') ?><?= kpi_card('Partner payouts paid', money_short($s['payouts_paid']), 'send', 'brand') ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Monthly revenue vs expenses</h2></div><div class="card-body">
    <?= chart(['type' => 'bar', 'format' => 'inr', 'labels' => array_map(fn($m) => date('M y', strtotime($m . '-01')), array_keys($months)), 'datasets' => [['label' => 'Commission revenue', 'data' => array_column($months, 'rev')], ['label' => 'Operational expenses', 'data' => array_column($months, 'exp')]]], 'h-72') ?></div></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Cost breakdown</h2></div><div class="card-body">
    <?= chart(['type' => 'doughnut', 'format' => 'inr', 'labels' => ['Partner commissions', 'Employee incentives', 'Payroll', 'Expenses'], 'datasets' => [['label' => 'Cost', 'data' => [(float) $s['partner_payable'], (float) $s['employee_incentives'], (float) $s['payroll'], (float) $s['expenses']]]]], 'h-72') ?></div></div>
  <div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Disbursement volume trend</h2></div><div class="card-body">
    <?= chart(['type' => 'line', 'format' => 'inr', 'labels' => array_map(fn($m) => date('M y', strtotime($m . '-01')), array_keys($months)), 'datasets' => [['label' => 'Disbursed (customer loans)', 'data' => array_column($months, 'vol')]]]) ?></div></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Branch revenue & expenses</h2></div>
    <?= data_table($branch, ['b' => ['Branch', fn($r) => e($r['name'])], 'r' => ['Revenue', fn($r) => e(money_short($r['rev']))], 'x' => ['Expenses', fn($r) => e(money_short($r['exp']))]], null, 'bf') ?></div>
</div>
