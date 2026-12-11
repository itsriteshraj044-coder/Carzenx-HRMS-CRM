<?php
$canEdit = can('leads.edit');
$fill = fn(string $body) => strtr($body, $vars);
$actions = '<a class="btn-secondary" href="' . e(tel_link($l['mobile'])) . '">' . icon('phone') . 'Call</a><a class="btn-secondary" target="_blank" rel="noopener" href="' . e(whatsapp_link($l['mobile'])) . '">' . icon('message-circle', 'h-4 w-4 text-emerald-600') . 'WhatsApp</a>';
if ($canEdit) $actions .= btn_link('Edit', '/leads/' . $l['id'] . '/edit', 'pencil');
if (!$l['converted_at'] && can('loans.create') && !$l['is_terminal']) $actions .= btn_link('Convert to application', '/leads/' . $l['id'] . '/convert', 'file-plus', 'btn-primary');
echo page_header($l['name'], $l['lead_code'] . ' · created ' . fmt_datetime($l['created_at']), $actions);
?>
<?php if ($l['archived_at']): ?><div class="mb-4 rounded-xl border border-ink-200 bg-ink-50 p-3 text-sm dark:border-ink-700 dark:bg-ink-800">This lead is archived<?= $l['merged_into_id'] ? ' (merged into another lead)' : '' ?>.</div><?php endif; ?>
<?php if ($dups && !$l['merged_into_id']): ?>
<div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
  <strong>Possible duplicates:</strong> <?php foreach ($dups as $d) echo '<a class="link mx-1" href="' . e(url('/leads/' . $d['id'])) . '">' . e($d['lead_code'] . ' · ' . $d['name'] . ' (' . $d['stage'] . ')') . '</a>'; ?>
  <?php if (can('leads.merge')): ?><form method="post" action="<?= e(url('/leads/' . $l['id'] . '/merge')) ?>" data-ajax class="mt-2 flex flex-wrap items-center gap-2"><?= csrf_field() ?>
    <label for="merge_into" class="text-xs">Merge this lead into:</label><select id="merge_into" name="merge_into" class="input w-auto py-1.5 text-sm"><?php foreach ($dups as $d) echo '<option value="' . e($d['lead_code']) . '">' . e($d['lead_code']) . '</option>'; ?></select>
    <button class="btn-secondary btn-sm" type="submit" data-confirm="Merge this lead into the selected lead? Activities, follow-ups and documents move across; this lead is archived with an audit record.">Merge</button></form><?php endif; ?>
</div>
<?php endif; ?>

<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-header"><div class="flex flex-wrap items-center gap-2"><?= stage_badge($l['stage'], $l['color']) ?><?= priority_badge($l['priority']) ?><?php foreach ($tags as $t) echo '<span class="chip">#' . e($t) . '</span>'; ?></div>
      <span class="text-xs text-ink-500">Owner: <strong><?= e($l['owner'] ?? 'Unassigned') ?></strong></span></div>
      <div class="card-body"><dl class="dl">
        <?php foreach ([['Mobile', $l['mobile']], ['Alternate', $l['alt_mobile']], ['Email', $l['email']], ['City', trim(($l['city'] ?? '') . ', ' . ($l['state'] ?? ''), ', ') . ' ' . ($l['pincode'] ?? '')], ['Employment', humanize($l['employment_type'])], ['Monthly income', $l['monthly_income'] ? money($l['monthly_income']) : null],
            ['Product', $l['product']], ['Loan amount', $l['loan_amount'] ? money($l['loan_amount']) : null], ['Preferred bank', $l['bank']], ['Vehicle', trim(($l['vehicle_make'] ?? '') . ' ' . ($l['vehicle_model'] ?? '') . ' ' . ($l['vehicle_variant'] ?? '') . ($l['vehicle_year'] ? ' (' . $l['vehicle_year'] . ')' : ''))],
            ['Registration', $l['vehicle_reg_no']], ['Vehicle value', $l['vehicle_value'] ? money($l['vehicle_value']) : null], ['Down payment', $l['down_payment'] ? money($l['down_payment']) : null], ['Source', $l['source']], ['Branch', $l['branch']],
            ['Dealer', $l['dealer']], ['DSA', $l['dsa']], ['Referred by', trim((string) $l['referrer'])], ['UTM', trim(implode(' / ', array_filter([$l['utm_source'], $l['utm_medium'], $l['utm_campaign']])))], ['Consent', $l['consent_given'] ? 'Recorded' : 'Not recorded']] as [$k, $v]): ?>
          <div><dt><?= e($k) ?></dt><dd><?= e($v ?: '—') ?></dd></div>
        <?php endforeach; ?>
        <?php if ($l['business_info']): ?><div class="sm:col-span-2 lg:col-span-3"><dt>Business / employer</dt><dd><?= e($l['business_info']) ?></dd></div><?php endif; ?>
        <?php if ($l['notes']): ?><div class="sm:col-span-2 lg:col-span-3"><dt>Notes</dt><dd class="whitespace-pre-line"><?= e($l['notes']) ?></dd></div><?php endif; ?>
        <?php if ($l['lost_reason']): ?><div class="sm:col-span-2 lg:col-span-3"><dt>Lost / rejection reason</dt><dd><?= e($l['lost_reason']) ?></dd></div><?php endif; ?>
      </dl></div></div>

    <?php if ($canEdit && !$l['archived_at']): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Log activity</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/activity')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Activity type">
          <?php foreach (['call' => ['Call', 'phone'], 'whatsapp' => ['WhatsApp', 'message-circle'], 'email' => ['Email', 'mail'], 'meeting' => ['Meeting', 'users'], 'note' => ['Note', 'sticky-note']] as $k => [$lbl, $ic]): ?>
            <label class="chip cursor-pointer has-[:checked]:border-brand-600 has-[:checked]:bg-brand-600 has-[:checked]:text-white"><input type="radio" name="type" value="<?= $k ?>" class="sr-only" <?= $k === 'call' ? 'checked' : '' ?>><?= icon($ic, 'h-3.5 w-3.5') ?><?= $lbl ?></label>
          <?php endforeach; ?>
        </div>
        <textarea name="body" class="input" rows="3" required placeholder="Call outcome, customer response, next steps…" aria-label="Details"></textarea>
        <div class="flex justify-end"><button class="btn-primary" type="submit">Save activity</button></div>
      </form>
      <?php if ($templates): ?><div class="mt-4 border-t border-ink-100 pt-4 dark:border-ink-800"><div class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-500">Message templates (opens WhatsApp / email on your device — not an automated API)</div><div class="flex flex-wrap gap-2">
        <?php foreach ($templates as $t): $msg = $fill($t['body']); ?>
          <?php if ($t['channel'] === 'whatsapp'): ?><a class="chip" target="_blank" rel="noopener" href="<?= e(whatsapp_link($l['mobile'], $msg)) ?>"><?= icon('message-circle', 'h-3.5 w-3.5 text-emerald-600') ?><?= e($t['name']) ?></a>
          <?php elseif ($t['channel'] === 'email' && $l['email']): ?><a class="chip" href="mailto:<?= e($l['email']) ?>?subject=<?= rawurlencode($fill((string) $t['subject'])) ?>&amp;body=<?= rawurlencode($msg) ?>"><?= icon('mail', 'h-3.5 w-3.5') ?><?= e($t['name']) ?></a>
          <?php elseif ($t['channel'] === 'sms'): ?><button type="button" class="chip" data-copy="<?= e($msg) ?>"><?= icon('copy', 'h-3.5 w-3.5') ?><?= e($t['name']) ?></button><?php endif; ?>
        <?php endforeach; ?></div></div><?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div class="card"><div class="card-header"><h2 class="card-title">Activity timeline</h2></div><div class="card-body">
      <?php foreach ($activities as $a): ?>
        <div class="timeline-item"><span class="timeline-dot <?= in_array($a['type'], ['stage_change', 'conversion'], true) ? 'bg-violet-500' : ($a['type'] === 'assignment' ? 'bg-amber-500' : '') ?>"></span>
          <div class="text-sm"><span class="font-semibold"><?= e($a['title']) ?></span> <span class="text-xs text-ink-500">· <?= e($a['user_name'] ?? 'System') ?> · <?= e(fmt_datetime($a['created_at'])) ?></span></div>
          <?php if ($a['body']): ?><div class="mt-1 whitespace-pre-line text-sm text-ink-600 dark:text-ink-300"><?= e($a['body']) ?></div><?php endif; ?></div>
      <?php endforeach; ?>
      <?php if (!$activities) echo empty_state('No activity yet', '', 'history'); ?>
    </div></div>
  </div>

  <div class="space-y-5">
    <?php if ($canEdit && $transitions && !$l['archived_at']): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Move stage</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/stage')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('stage_id', ['label' => 'Next stage', 'type' => 'select', 'required' => true, 'col' => 'full'], null, array_column($transitions, 'name', 'id')) ?>
        <?= form_field('remarks', ['label' => 'Remarks', 'type' => 'textarea', 'col' => 'full', 'rows' => 2]) ?>
        <button class="btn-primary w-full" type="submit">Update stage</button></form></div></div>
    <?php endif; ?>
    <?php if (can('leads.assign') && !$l['archived_at']): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Assignment</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/assign')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('assigned_to', ['label' => 'Owner', 'type' => 'select', 'col' => 'full', 'placeholder_option' => 'Unassigned'], $l['assigned_to'], $users) ?>
        <?= form_field('remarks', ['label' => 'Reason (optional)', 'col' => 'full']) ?>
        <button class="btn-secondary w-full" type="submit">Reassign</button></form></div></div>
    <?php endif; ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Follow-ups</h2><?= can('followups.create') ? btn_link('Schedule', '/follow-ups/create?related_type=lead&related_id=' . $l['id'], 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Schedule follow-up']) : '' ?></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($followups as $f): ?>
        <li class="px-4 py-3 text-sm"><div class="flex items-center justify-between gap-2"><span class="font-medium"><?= e(humanize($f['type'])) ?> · <?= e(fmt_datetime($f['scheduled_at'])) ?></span><?= badge($f['status'] === 'pending' && $f['scheduled_at'] < now() ? 'overdue' : $f['status'], $f['status'] === 'pending' && $f['scheduled_at'] < now() ? 'Overdue' : null) ?></div>
          <div class="text-xs text-ink-500"><?= e($f['owner'] ?? '') ?><?= $f['outcome'] ? ' · ' . e(humanize($f['outcome'])) : '' ?></div><?php if ($f['notes']): ?><div class="mt-1 text-xs"><?= e(str_limit($f['notes'], 140)) ?></div><?php endif; ?></li>
      <?php endforeach; ?><?php if (!$followups) echo '<li>' . empty_state('No follow-ups', '', 'phone-call') . '</li>'; ?></ul></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Documents</h2><?= can('documents.upload') ? btn_link('Upload', '/documents/upload?lead_id=' . $l['id'], 'upload', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Upload document']) : '' ?></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($docs as $d): ?><li class="flex items-center justify-between gap-2 px-4 py-2.5 text-sm"><span><?= e($d['type_name']) ?> <span class="text-xs text-ink-500">v<?= (int) $d['version'] ?></span></span><span class="flex items-center gap-2"><?= badge($d['status']) ?><?= can('documents.download') ? '<a class="link text-xs" target="_blank" rel="noopener" href="' . e(url('/documents/' . $d['id'] . '/view')) . '">View</a>' : '' ?></span></li><?php endforeach; ?>
      <?php if (!$docs) echo '<li>' . empty_state('No documents', '', 'folder') . '</li>'; ?></ul></div>
    <?php if ($apps): ?><div class="card"><div class="card-header"><h2 class="card-title">Loan applications</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($apps as $a): ?><li><a class="flex items-center justify-between px-4 py-2.5 text-sm hover:bg-ink-50 dark:hover:bg-ink-800" href="<?= e(url('/loans/' . $a['id'])) ?>"><span class="font-medium"><?= e($a['application_no']) ?></span><?= stage_badge($a['stage'], $a['color']) ?></a></li><?php endforeach; ?></ul></div><?php endif; ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Stage history</h2></div><div class="card-body space-y-2 text-xs">
      <?php foreach ($history as $h): ?><div><span class="font-semibold"><?= e(($h['from_name'] ? $h['from_name'] . ' → ' : '') . $h['to_name']) ?></span> <span class="text-ink-500">· <?= e($h['by_name'] ?? 'System') ?> · <?= e(fmt_datetime($h['created_at'])) ?></span><?= $h['remarks'] ? '<div class="text-ink-600 dark:text-ink-300">' . e($h['remarks']) . '</div>' : '' ?></div><?php endforeach; ?></div></div>
    <div class="flex flex-wrap gap-2">
      <?= $canEdit ? post_button($l['archived_at'] ? 'Restore' : 'Archive', '/leads/' . $l['id'] . '/archive', 'btn-ghost btn-sm', 'archive', ['confirm' => $l['archived_at'] ? 'Restore this lead?' : 'Archive this lead?']) : '' ?>
      <?= can('leads.delete') && !$l['converted_at'] ? post_button('Delete', '/leads/' . $l['id'] . '/delete', 'btn-ghost btn-sm text-red-600', 'trash-2', ['confirm' => 'Delete this lead?', 'danger' => true]) : '' ?>
    </div>
  </div>
</div>
