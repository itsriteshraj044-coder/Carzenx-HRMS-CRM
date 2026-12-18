<?php
$actions = '';
if ($c['status'] === 'calculated' && can('commissions.approve')) $actions .= post_button('Approve', '/commissions/' . $c['id'] . '/approve', 'btn-success', 'check', ['confirm' => 'Approve this commission? (Maker-checker: you must not be the user who calculated it.)']);
echo page_header($c['commission_no'] . ' · ' . $c['party_name'], $parties[$c['party_type']] . ' · ' . ucfirst($c['direction']) . ' · ' . $c['application_no'], $actions . badge($c['status'], $statuses[$c['status']]));
?>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
  <?= kpi_card('Base amount', money_short($c['base_amount']), 'banknote') ?><?= kpi_card('Gross', money($c['gross_amount']), 'calculator', 'violet') ?>
  <?= kpi_card('TDS', money($c['tds_amount']), 'receipt', 'amber', $c['tds_percent'] . '%') ?><?= kpi_card('Adjustments', money($c['adjustments_total']), 'sliders-horizontal', 'sky') ?>
  <?= kpi_card('Net', money($c['net_amount']), 'badge-indian-rupee', 'green', 'Outstanding ' . money($outstanding)) ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-header"><h2 class="card-title">Calculation</h2></div><div class="card-body text-sm">
      <p class="rounded-lg bg-ink-50 p-3 font-mono text-xs dark:bg-ink-800"><?= e($c['rule_snapshot']) ?></p>
      <dl class="dl mt-4"><div><dt>Lender</dt><dd><?= e($c['bank']) ?></dd></div><div><dt>Disbursed on</dt><dd><?= e(fmt_date($c['disbursement_date'])) ?></dd></div><div><dt>Application</dt><dd><a class="link" href="<?= e(url('/loans/' . $c['loan_application_id'])) ?>"><?= e($c['application_no']) ?></a></dd></div>
        <div><dt>Calculated by</dt><dd><?= e(($c['created_name'] ?? 'System') . ' · ' . fmt_datetime($c['created_at'])) ?></dd></div><div><dt>Approved by</dt><dd><?= e($c['approved_name'] ? $c['approved_name'] . ' · ' . fmt_datetime($c['approved_at']) : '—') ?></dd></div></dl>
    </div></div>
    <?php if ($c['direction'] === 'receivable'): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Receipts from lender</h2></div>
      <?= data_table($receipts, ['d' => ['Received on', fn($r) => e(fmt_date($r['received_on']))], 'a' => ['Amount', fn($r) => e(money($r['amount']))], 'ref' => ['Reference', fn($r) => e($r['reference'])], 'b' => ['Recorded by', fn($r) => e($r['by_name'] ?? '')]], null, 'rc', empty_state('No receipts yet', '', 'wallet')) ?>
      <?php if (can('commissions.receive') && in_array($c['status'], ['approved', 'partially_received'], true)): ?>
      <form method="post" action="<?= e(url('/commissions/' . $c['id'] . '/receipt')) ?>" data-ajax data-on-success="reload" enctype="multipart/form-data" class="grid gap-3 border-t border-ink-100 p-4 sm:grid-cols-5 dark:border-ink-800"><?= csrf_field() ?>
        <?= form_field('amount', ['label' => 'Amount (₹)', 'type' => 'money', 'required' => true], $outstanding) ?><?= form_field('received_on', ['label' => 'Received on', 'type' => 'date', 'required' => true], date('Y-m-d')) ?>
        <?= form_field('reference', ['label' => 'Bank / UTR reference', 'required' => true]) ?><?= form_field('file', ['label' => 'Advice (optional)', 'type' => 'file']) ?>
        <div class="flex items-end"><button class="btn-primary w-full" type="submit">Record receipt</button></div></form>
      <?php endif; ?></div>
    <?php else: ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Payouts</h2></div>
      <?= data_table($payouts, ['n' => ['Payout', fn($p) => e($p['payout_no'])], 'a' => ['Amount in payout', fn($p) => e(money($p['item_net']))], 's' => ['Status', fn($p) => badge($p['status'])], 'd' => ['Paid on', fn($p) => e(fmt_date($p['paid_at']))]], fn($p) => '/payouts/' . $p['id'], 'po', empty_state('Not yet in a payout', '', 'wallet')) ?></div>
    <?php endif; ?>
  </div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Adjustments & reversals</h2></div><div class="card-body space-y-3 text-sm">
      <?php foreach ($adjustments as $a): ?>
        <div class="rounded-lg border border-ink-100 p-3 dark:border-ink-800"><div class="flex justify-between"><span class="font-semibold"><?= e(humanize($a['type'])) ?> · <?= e(money($a['amount'])) ?></span><?= badge($a['status']) ?></div>
          <div class="text-xs text-ink-500"><?= e($a['by_name'] . ' · ' . fmt_datetime($a['created_at'])) ?><?= $a['approved_name'] ? ' · reviewed by ' . e($a['approved_name']) : '' ?></div><div class="mt-1 text-xs"><?= e($a['reason']) ?></div>
          <?php if ($a['status'] === 'pending' && can('commissions.approve')): ?><div class="mt-2 flex gap-2"><?= post_button('Approve', '/commission-adjustments/' . $a['id'] . '/review', 'btn-success btn-sm', '', ['fields' => ['decision' => 'approve'], 'ajax' => true, 'confirm' => 'Approve this adjustment?']) ?><?= post_button('Reject', '/commission-adjustments/' . $a['id'] . '/review', 'btn-secondary btn-sm', '', ['fields' => ['decision' => 'reject'], 'ajax' => true, 'confirm' => 'Reject?']) ?></div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$adjustments) echo '<p class="text-ink-500">No adjustments.</p>'; ?>
      <?php if (can('commissions.adjust') && !in_array($c['status'], ['reversed', 'cancelled'], true)): ?>
        <form method="post" action="<?= e(url('/commissions/' . $c['id'] . '/adjust')) ?>" data-ajax data-on-success="reload" class="space-y-3 border-t border-ink-100 pt-3 dark:border-ink-800"><?= csrf_field() ?>
          <?= form_field('type', ['label' => 'Type', 'type' => 'select', 'required' => true, 'col' => 'full', 'options' => ['adjustment' => 'Adjustment (+/−)', 'clawback' => 'Clawback', 'reversal' => 'Full reversal']]) ?>
          <?= form_field('amount', ['label' => 'Amount before TDS (negative reduces)', 'type' => 'decimal', 'col' => 'full', 'show_when' => 'type=adjustment,clawback']) ?>
          <?= form_field('reason', ['label' => 'Reason', 'type' => 'textarea', 'required' => true, 'col' => 'full', 'rows' => 2]) ?>
          <button class="btn-secondary w-full" type="submit">Submit for approval</button></form>
      <?php endif; ?>
    </div></div>
  </div>
</div>
