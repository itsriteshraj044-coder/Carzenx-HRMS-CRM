<?php
$actions = '<a class="btn-secondary" href="' . e(tel_link($c['mobile'])) . '">' . icon('phone') . 'Call</a><a class="btn-secondary" target="_blank" rel="noopener" href="' . e(whatsapp_link($c['mobile'])) . '">' . icon('message-circle', 'h-4 w-4 text-emerald-600') . 'WhatsApp</a>'
    . (can('loans.create') ? btn_link('New application', '/loans/create?customer_id=' . $c['id'], 'file-plus', 'btn-primary') : '') . (can('customers.edit') ? btn_link('Edit', '/customers/' . $c['id'] . '/edit', 'pencil', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Edit customer']) : '');
echo page_header($c['name'], $c['customer_code'] . ' · Relationship manager: ' . ($c['rm'] ?? '—'), $actions);
$active = array_filter($apps, fn($a) => !$a['is_terminal']);
$disb = array_sum(array_map(fn($a) => (float) $a['disbursed_amount'], $apps));
?>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
  <?= kpi_card('Active applications', (string) count($active), 'file-text') ?><?= kpi_card('All applications', (string) count($apps), 'files', 'violet') ?>
  <?= kpi_card('Total disbursed', money_short($disb), 'banknote', 'green') ?><?= kpi_card('Documents', (string) count($docs), 'folder', 'sky') ?>
</div>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-header"><h2 class="card-title">Applications</h2></div>
      <?= data_table($apps, ['n' => ['Application', fn($a) => '<span class="font-semibold">' . e($a['application_no']) . '</span><div class="text-xs text-ink-500">' . e($a['product']) . '</div>'], 'amt' => ['Requested', fn($a) => e(money_short($a['requested_amount']))], 'd' => ['Disbursed', fn($a) => $a['disbursed_amount'] ? e(money_short($a['disbursed_amount'])) : '—'], 's' => ['Stage', fn($a) => stage_badge($a['stage'], $a['color'])]], fn($a) => '/loans/' . $a['id'], 'apps', empty_state('No applications', '', 'file-text')) ?></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Bank submissions</h2></div>
      <?= data_table($submissions, ['b' => ['Lender', fn($s) => e($s['bank'])], 'a' => ['Application', fn($s) => e($s['application_no'])], 's' => ['Lender status', fn($s) => badge($s['status'])], 'd' => ['Submitted', fn($s) => e(fmt_date($s['submitted_at']))]], null, 'subs', empty_state('No submissions', '', 'landmark')) ?></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Customer timeline</h2></div><div class="card-body">
      <?php foreach ($timeline as $t): ?><div class="timeline-item"><span class="timeline-dot <?= $t['kind'] === 'application' ? 'bg-violet-500' : '' ?>"></span><div class="text-sm font-semibold"><?= e($t['title']) ?></div><div class="text-xs text-ink-500"><?= e(fmt_datetime($t['created_at'])) ?></div><?= $t['body'] ? '<div class="mt-1 text-xs">' . e(str_limit($t['body'], 200)) . '</div>' : '' ?></div><?php endforeach; ?>
      <?php if (!$timeline) echo empty_state('No activity yet', '', 'history'); ?></div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Communication history</h2></div>
      <?= data_table($comms, ['w' => ['When', fn($x) => e(fmt_datetime($x['created_at']))], 'c' => ['Channel', fn($x) => e(humanize($x['channel']))], 'b' => ['Message', fn($x) => e(str_limit($x['body'], 90))], 'u' => ['By', fn($x) => e($x['user_name'] ?? '')]], null, 'comms', empty_state('No communication logged', '', 'message-square')) ?></div>
  </div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Profile</h2><?= can('customers.sensitive') && !$reveal && $c['pan_last4'] ? '<a class="btn-ghost btn-sm" href="?reveal=1">' . icon('eye') . 'Reveal PAN</a>' : '' ?></div><div class="card-body space-y-2 text-sm">
      <?php foreach ([['Mobile', $c['mobile']], ['Alternate', $c['alt_mobile']], ['Email', $c['email']], ['City', trim(($c['city'] ?? '') . ', ' . ($c['state'] ?? ''), ', ')], ['Employment', humanize($c['employment_type'])], ['Monthly income', $c['monthly_income'] ? money($c['monthly_income']) : null], ['PAN', $reveal ? $pan : ($c['pan_last4'] ? '••••••' . $c['pan_last4'] : null)], ['Branch', $c['branch']]] as [$k, $v]): ?>
        <div class="flex justify-between gap-3"><span class="text-muted"><?= e($k) ?></span><span class="text-right font-medium"><?= e($v ?: '—') ?></span></div>
      <?php endforeach; ?></div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Vehicles</h2><?= can('customers.create') ? btn_link('Add', '/vehicles/create?customer_id=' . $c['id'], 'plus', 'btn-ghost btn-sm', ['data-slideover' => '', 'data-title' => 'Add vehicle']) : '' ?></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($vehicles as $v): ?><li><a class="block px-4 py-2.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/vehicles/' . $v['id'])) ?>"><span class="font-medium"><?= e($v['make'] . ' ' . $v['model']) ?></span> <span class="text-xs text-ink-500"><?= e($v['registration_number'] ?? 'New') ?> · <?= e($v['manufacturing_year'] ?? '') ?></span></a></li><?php endforeach; ?>
      <?php if (!$vehicles) echo '<li>' . empty_state('No vehicles', '', 'car') . '</li>'; ?></ul></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Documents</h2><?= can('documents.upload') ? btn_link('Upload', '/documents/upload?customer_id=' . $c['id'], 'upload', 'btn-ghost btn-sm', ['data-slideover' => '', 'data-title' => 'Upload document']) : '' ?></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($docs as $d): ?><li class="flex items-center justify-between gap-2 px-4 py-2.5 text-sm"><span><?= e($d['type_name']) ?></span><span class="flex items-center gap-2"><?= badge($d['status']) ?><?= can('documents.download') ? '<a class="link text-xs" target="_blank" rel="noopener" href="' . e(url('/documents/' . $d['id'] . '/view')) . '">View</a>' : '' ?></span></li><?php endforeach; ?>
      <?php if (!$docs) echo '<li>' . empty_state('No documents', '', 'folder') . '</li>'; ?></ul></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Leads</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($leads as $l): ?><li><a class="flex items-center justify-between px-4 py-2.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/leads/' . $l['id'])) ?>"><span><?= e($l['lead_code']) ?></span><?= stage_badge($l['stage'], $l['color']) ?></a></li><?php endforeach; ?></ul></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Follow-ups</h2><?= can('followups.create') ? btn_link('Schedule', '/follow-ups/create?related_type=customer&related_id=' . $c['id'], 'plus', 'btn-ghost btn-sm', ['data-slideover' => '', 'data-title' => 'Schedule follow-up']) : '' ?></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($followups as $f): ?><li class="px-4 py-2.5 text-sm"><div class="flex justify-between"><span><?= e(humanize($f['type']) . ' · ' . fmt_datetime($f['scheduled_at'])) ?></span><?= badge($f['status']) ?></div><div class="text-xs text-ink-500"><?= e($f['owner'] ?? '') ?></div></li><?php endforeach; ?></ul></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Consent records</h2></div><div class="card-body space-y-2 text-xs">
      <?php foreach ($consent as $cr): ?><div><span class="font-semibold"><?= e($cr['purpose']) ?></span> · <?= e(humanize($cr['channel'])) ?> · <?= e(fmt_datetime($cr['created_at'])) ?><?= $cr['withdrawn_at'] ? ' ' . badge('withdrawn', 'Withdrawn') : '' ?></div><?php endforeach; ?>
      <?php if (!$consent) echo '<p class="text-ink-500">No consent recorded.</p>'; ?></div></div>
    <?php if ($rto): ?><div class="card"><div class="card-header"><h2 class="card-title">RTO services</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($rto as $r): ?><li><a class="flex justify-between px-4 py-2.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/rto-requests/' . $r['id'])) ?>"><span><?= e($r['request_no'] . ' · ' . humanize($r['service_type'])) ?></span><?= badge($r['status']) ?></a></li><?php endforeach; ?></ul></div><?php endif; ?>
  </div>
</div>
