<?php echo page_header($t['subject'], $t['ticket_no'] . ' · ' . ($cats[$t['category']] ?? '') . ' · raised by ' . trim($t['first_name'] . ' ' . $t['last_name']), badge($t['status']) . ' ' . priority_badge($t['priority'])); ?>
<div class="grid gap-5 lg:grid-cols-3">
  <div class="card lg:col-span-2"><div class="card-body space-y-5">
    <div class="rounded-xl bg-ink-50 p-4 text-sm dark:bg-ink-800"><div class="mb-1 text-xs text-ink-500"><?= e(fmt_datetime($t['created_at'])) ?></div><div class="whitespace-pre-line"><?= e($t['description']) ?></div></div>
    <?php foreach ($comments as $c): $mine = (int) $c['user_id'] === App\Core\Auth::id(); ?>
      <div class="flex <?= $mine ? 'justify-end' : '' ?>"><div class="max-w-[85%] rounded-xl p-3 text-sm <?= $mine ? 'bg-brand-600 text-white' : 'bg-ink-100 dark:bg-ink-800' ?>">
        <div class="mb-1 text-xs <?= $mine ? 'text-brand-100' : 'text-ink-500' ?>"><?= e($c['name'] ?? 'User') ?> · <?= e(time_ago($c['created_at'])) ?></div><div class="whitespace-pre-line"><?= e($c['body']) ?></div></div></div>
    <?php endforeach; ?>
    <?php if ($t['resolution']): ?><div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100"><strong>Resolution:</strong> <?= nl2br(e($t['resolution'])) ?></div><?php endif; ?>
    <?php if ($t['status'] !== 'closed'): ?>
      <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/comment')) ?>" data-ajax data-on-success="reload" class="space-y-2"><?= csrf_field() ?>
        <label class="label" for="reply">Reply</label><textarea id="reply" class="input" name="body" rows="3" required></textarea>
        <div class="flex justify-end"><button class="btn-primary" type="submit"><?= icon('send') ?>Send</button></div></form>
    <?php endif; ?>
  </div></div>
  <?php if ($staff): ?>
  <div class="card"><div class="card-header"><h2 class="card-title">Manage ticket</h2></div><div class="card-body">
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/status')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
      <?= form_field('status', ['label' => 'Status', 'type' => 'select', 'required' => true, 'col' => 'full', 'options' => ['open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved', 'closed' => 'Closed']], $t['status']) ?>
      <?= form_field('assigned_to', ['label' => 'Assigned to', 'type' => 'select', 'col' => 'full'], $t['assigned_to'], $staff) ?>
      <?= form_field('resolution', ['label' => 'Resolution', 'type' => 'textarea', 'col' => 'full'], $t['resolution']) ?>
      <button class="btn-primary w-full" type="submit">Update</button></form></div></div>
  <?php endif; ?>
</div>
