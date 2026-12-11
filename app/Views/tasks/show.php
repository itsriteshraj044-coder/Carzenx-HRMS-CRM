<?php
$actions = (can('tasks.edit') ? btn_link('Edit', '/tasks/' . $t['id'] . '/edit', 'pencil', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Edit task']) : '') . (can('tasks.create') && !$t['parent_id'] ? btn_link('Subtask', '/tasks/create?parent_id=' . $t['id'], 'list-plus', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'New subtask']) : '')
    . (can('tasks.delete') ? post_button('Delete', '/tasks/' . $t['id'] . '/delete', 'btn-ghost text-red-600', 'trash-2', ['confirm' => 'Delete this task and its subtasks?', 'danger' => true]) : '');
echo page_header($t['title'], $t['task_no'] . ' · created by ' . ($t['creator'] ?? 'system') . ' ' . time_ago($t['created_at']), $actions);
$done = count(array_filter($checklist, fn($c) => $c['is_done']));
?>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-body">
      <div class="mb-4 flex flex-wrap items-center gap-2"><?= priority_badge($t['priority']) ?><?= badge($t['status'], $statuses[$t['status']]) ?><?= $t['category'] ? '<span class="chip">' . e($t['category']) . '</span>' : '' ?><?= $related ? '<a class="chip" href="' . e(url($related['url'])) . '">' . icon('link', 'h-3 w-3') . e($related['label']) . '</a>' : '' ?></div>
      <div class="whitespace-pre-line text-sm"><?= $t['description'] ? e($t['description']) : '<span class="text-muted">No description.</span>' ?></div>
    </div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Checklist</h2><span class="text-sm text-ink-500"><?= $done ?>/<?= count($checklist) ?></span></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($checklist as $c): ?><li class="px-4 py-2"><form method="post" action="<?= e(url('/task-checklist/' . $c['id'] . '/toggle')) ?>" data-ajax data-on-success="reload"><?= csrf_field() ?><button type="submit" class="flex w-full items-center gap-3 text-left text-sm"><?= icon($c['is_done'] ? 'square-check' : 'square', 'h-5 w-5 ' . ($c['is_done'] ? 'text-emerald-600' : 'text-ink-400')) ?><span class="<?= $c['is_done'] ? 'text-ink-400 line-through' : '' ?>"><?= e($c['title']) ?></span></button></form></li><?php endforeach; ?></ul>
      <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/checklist')) ?>" data-ajax data-on-success="reload" class="flex gap-2 border-t border-ink-100 p-3 dark:border-ink-800"><?= csrf_field() ?><input class="input" name="title" placeholder="Add an item" required aria-label="Checklist item"><button class="btn-secondary" type="submit">Add</button></form></div>
    <?php if ($subtasks): ?><div class="card"><div class="card-header"><h2 class="card-title">Subtasks</h2></div><?= data_table($subtasks, ['t' => ['Subtask', fn($s) => e($s['title'])], 'a' => ['Assignee', fn($s) => e($s['assignee'] ?? '—')], 's' => ['Status', fn($s) => badge($s['status'])]], fn($s) => '/tasks/' . $s['id']) ?></div><?php endif; ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Activity & comments</h2></div><div class="card-body space-y-3">
      <?php foreach ($comments as $c): ?>
        <?php if ($c['is_system']): ?><div class="text-xs text-ink-500"><?= icon('dot', 'inline h-3 w-3') ?><?= e(($c['name'] ?? 'System') . ' · ' . $c['body'] . ' · ' . time_ago($c['created_at'])) ?></div>
        <?php else: ?><div class="rounded-xl bg-ink-50 p-3 text-sm dark:bg-ink-800"><div class="mb-1 text-xs text-ink-500"><?= e(($c['name'] ?? '') . ' · ' . time_ago($c['created_at'])) ?></div><div class="whitespace-pre-line"><?= e($c['body']) ?></div></div><?php endif; ?>
      <?php endforeach; ?>
      <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/comment')) ?>" data-ajax data-on-success="reload" class="space-y-2"><?= csrf_field() ?><textarea class="input" name="body" rows="2" required placeholder="Write a comment…" aria-label="Comment"></textarea><div class="flex justify-end"><button class="btn-primary btn-sm" type="submit">Comment</button></div></form>
    </div></div>
  </div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Status</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/status')) ?>" data-ajax data-on-success="reload" class="flex gap-2"><?= csrf_field() ?><select name="status" class="input" aria-label="Status"><?= options($statuses, $t['status']) ?></select><button class="btn-primary" type="submit">Update</button></form>
      <div class="mt-4 space-y-2 text-sm"><div class="flex justify-between"><span class="text-muted">Assignee</span><span><?= e($t['assignee'] ?? '—') ?></span></div><div class="flex justify-between"><span class="text-muted">Due</span><span class="<?= $t['due_at'] && $t['due_at'] < now() && $t['status'] !== 'done' ? 'font-semibold text-red-600' : '' ?>"><?= e(fmt_datetime($t['due_at'])) ?></span></div>
        <div class="flex justify-between"><span class="text-muted">Reminder</span><span><?= e(fmt_datetime($t['reminder_at'])) ?></span></div><div class="flex justify-between"><span class="text-muted">Completed</span><span><?= e(fmt_datetime($t['completed_at'])) ?></span></div></div></div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Participants</h2></div><div class="card-body flex flex-wrap gap-2"><?php foreach ($participants as $p) echo '<span class="chip">' . e($p['name']) . '</span>'; ?><?= $participants ? '' : '<span class="text-sm text-ink-500">None</span>' ?></div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Attachments</h2></div>
      <ul class="divide-y divide-ink-100 dark:divide-ink-800"><?php foreach ($attachments as $a): ?><li class="flex items-center justify-between px-4 py-2 text-sm"><a class="link truncate" target="_blank" rel="noopener" href="<?= e(url('/task-attachments/' . $a['id'])) ?>"><?= e($a['original_name']) ?></a><span class="text-xs text-ink-500"><?= e(number_format($a['size'] / 1024)) ?> KB</span></li><?php endforeach; ?></ul>
      <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/attachments')) ?>" data-ajax data-on-success="reload" enctype="multipart/form-data" class="flex gap-2 border-t border-ink-100 p-3 dark:border-ink-800"><?= csrf_field() ?><input type="file" name="file" class="input" required aria-label="File"><button class="btn-secondary" type="submit">Upload</button></form></div>
  </div>
</div>
