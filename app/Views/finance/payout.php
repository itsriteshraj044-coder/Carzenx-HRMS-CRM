<?php
$actions = btn_link('Statement PDF', '/payouts/' . $p['id'] . '/statement', 'file-down');
if ($p['status'] === 'draft' && can('payouts.create')) $actions .= post_button('Submit for approval', '/payouts/' . $p['id'] . '/action', 'btn-primary', 'send', ['fields' => ['action' => 'submit'], 'confirm' => 'Submit this payout for approval?']);
if ($p['status'] === 'pending_approval' && can('payouts.approve')) $actions .= post_button('Approve', '/payouts/' . $p['id'] . '/action', 'btn-success', 'check', ['fields' => ['action' => 'approve'], 'confirm' => 'Approve this payout?']);
if (!in_array($p['status'], ['paid', 'cancelled'], true) && can('payouts.cancel')) $actions .= post_button('Cancel', '/payouts/' . $p['id'] . '/action', 'btn-ghost text-red-600', 'x', ['fields' => ['action' => 'cancel'], 'confirm' => 'Cancel this payout? Commissions return to approved.', 'input' => 'reason', 'required' => true, 'danger' => true]);
echo page_header($p['payout_no'] . ' · ' . $p['party_name'], ($parties[$p['party_type']] ?? '') . ' · ' . fmt_date($p['period_from']) . ' – ' . fmt_date($p['period_to']), $actions . badge($p['status']));
?>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
  <?= kpi_card('Gross', money($p['gross_amount']), 'calculator') ?><?= kpi_card('TDS', money($p['tds_amount']), 'receipt', 'amber') ?>
  <?= kpi_card('Adjustments', money($p['adjustments']), 'sliders-horizontal', 'sky') ?><?= kpi_card('Net payable', money($p['net_amount']), 'wallet', 'green') ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Included commissions</h2></div>
    <?= data_table($items, ['c' => ['Commission', fn($i) => '<a class="link" href="' . e(url('/commissions/' . $i['commission_id'])) . '">' . e($i['commission_no']) . '</a><div class="text-xs text-ink-500">' . e($i['application_no'] . ' · ' . $i['customer']) . '</div>'],
        'd' => ['Disbursed', fn($i) => e(fmt_date($i['disbursement_date']))], 'g' => ['Gross', fn($i) => e(money($i['gross_amount']))], 't' => ['TDS', fn($i) => e(money($i['tds_amount']))], 'a' => ['Adj.', fn($i) => e(money($i['adjustments']))], 'n' => ['Net', fn($i) => '<strong>' . e(money($i['net_amount'])) . '</strong>']]) ?></div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Workflow</h2></div><div class="card-body space-y-2 text-sm">
      <div class="flex justify-between"><span class="text-muted">Created</span><span><?= e(($names[$p['created_by']] ?? '') . ' · ' . fmt_date($p['created_at'])) ?></span></div>
      <div class="flex justify-between"><span class="text-muted">Approved</span><span><?= e($p['approved_by'] ? ($names[$p['approved_by']] ?? '') . ' · ' . fmt_date($p['approved_at']) : '—') ?></span></div>
      <div class="flex justify-between"><span class="text-muted">Paid</span><span><?= e($p['paid_at'] ? fmt_date($p['paid_at']) . ' · ' . strtoupper((string) $p['payment_mode']) : '—') ?></span></div>
      <div class="flex justify-between"><span class="text-muted">Reference</span><span><?= e($p['payment_reference'] ?? '—') ?></span></div>
      <?php if ($p['proof_file_id']): ?><a class="link" target="_blank" rel="noopener" href="<?= e(url('/payouts/' . $p['id'] . '/proof')) ?>">View payment proof</a><?php endif; ?>
      <?php if ($p['cancel_reason']): ?><div class="text-red-700">Cancelled: <?= e($p['cancel_reason']) ?></div><?php endif; ?>
      <?php if ($p['notes']): ?><div class="text-ink-600 dark:text-ink-300"><?= e($p['notes']) ?></div><?php endif; ?>
    </div></div>
    <?php if ($p['status'] === 'approved' && can('payouts.pay')): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Record payment</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/payouts/' . $p['id'] . '/action')) ?>" data-ajax data-on-success="reload" enctype="multipart/form-data" class="space-y-3"><?= csrf_field() ?><input type="hidden" name="action" value="pay">
        <?= form_field('paid_at', ['label' => 'Paid on', 'type' => 'date', 'required' => true, 'col' => 'full'], date('Y-m-d')) ?>
        <?= form_field('payment_mode', ['label' => 'Mode', 'type' => 'select', 'required' => true, 'col' => 'full', 'options' => ['neft' => 'NEFT', 'rtgs' => 'RTGS', 'imps' => 'IMPS', 'upi' => 'UPI', 'cheque' => 'Cheque', 'cash' => 'Cash', 'other' => 'Other']], 'neft') ?>
        <?= form_field('payment_reference', ['label' => 'UTR / cheque no.', 'required' => true, 'col' => 'full']) ?>
        <?= form_field('proof', ['label' => 'Payment proof (optional)', 'type' => 'file', 'col' => 'full']) ?>
        <button class="btn-primary w-full" type="submit" data-confirm="Record this payment? It cannot be undone; corrections need commission adjustments.">Mark as paid</button></form></div></div>
    <?php endif; ?>
  </div>
</div>
