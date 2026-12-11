<?php
echo page_header('Workflow stages', 'Rename, reorder and add stages; control which moves are allowed. Lender-confirmed stages (Sanctioned, Disbursed) are always set from bank submissions.');
$colors = array_combine($c = ['slate', 'gray', 'blue', 'indigo', 'violet', 'amber', 'orange', 'red', 'green', 'emerald', 'teal', 'cyan', 'sky', 'lime'], $c);
$groups = ['lead' => 'Lead stages', 'application' => 'Loan application stages'];
?>
<?php foreach ($groups as $entity => $glabel): $list = array_values(array_filter($stages, fn($s) => $s['entity'] === $entity)); ?>
<div class="card mb-5"><div class="card-header"><h2 class="card-title"><?= e($glabel) ?></h2></div>
  <div class="divide-y divide-ink-100 dark:divide-ink-800">
    <?php foreach ($list as $s): ?>
      <form method="post" action="<?= e(url('/workflow/stages/' . $s['id'])) ?>" data-ajax class="grid items-end gap-2 p-3 sm:grid-cols-12"><?= csrf_field() ?>
        <div class="sm:col-span-4"><label class="label">Name <span class="text-xs text-ink-400">(<?= e($s['code']) ?><?= $s['requires_lender_confirmation'] ? ', lender-confirmed' : '' ?>)</span></label><input class="input" name="name" value="<?= e($s['name']) ?>" required></div>
        <div class="sm:col-span-2"><label class="label">Order</label><input class="input" name="sort_order" value="<?= (int) $s['sort_order'] ?>" inputmode="numeric"></div>
        <div class="sm:col-span-2"><label class="label">Colour</label><select class="input" name="color"><?= options($colors, $s['color']) ?></select></div>
        <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="hidden" name="requires_remarks" value="0"><input type="checkbox" class="checkbox" name="requires_remarks" value="1"<?= checked($s['requires_remarks']) ?>>Remarks required</label>
        <label class="flex items-center gap-2 text-sm sm:col-span-1"><input type="hidden" name="is_active" value="0"><input type="checkbox" class="checkbox" name="is_active" value="1"<?= checked($s['is_active']) ?>>Active</label>
        <button class="btn-secondary btn-sm sm:col-span-1" type="submit">Save</button>
      </form>
    <?php endforeach; ?>
  </div>
  <form method="post" action="<?= e(url('/workflow/stages')) ?>" data-ajax data-on-success="reload" class="grid items-end gap-2 border-t border-ink-100 bg-ink-50/50 p-3 sm:grid-cols-12 dark:border-ink-800 dark:bg-ink-900/40"><?= csrf_field() ?><input type="hidden" name="entity" value="<?= $entity ?>">
    <div class="sm:col-span-4"><label class="label">New stage name</label><input class="input" name="name" required></div>
    <div class="sm:col-span-2"><label class="label">Order</label><input class="input" name="sort_order" value="<?= (int) (end($list)['sort_order'] ?? 0) + 5 ?>"></div>
    <div class="sm:col-span-2"><label class="label">Colour</label><select class="input" name="color"><?= options($colors, 'indigo') ?></select></div>
    <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="hidden" name="requires_remarks" value="0"><input type="checkbox" class="checkbox" name="requires_remarks" value="1">Remarks required</label>
    <button class="btn-primary btn-sm sm:col-span-2" type="submit">Add stage</button></form>
</div>
<?php endforeach; ?>

<div class="card"><div class="card-header"><h2 class="card-title">Allowed transitions</h2><span class="text-xs text-ink-500">Row = from, ticked column = may move to</span></div>
<form method="post" action="<?= e(url('/workflow/transitions')) ?>" data-ajax>
  <?= csrf_field() ?>
  <?php foreach ($groups as $entity => $glabel): $list = array_values(array_filter($stages, fn($s) => $s['entity'] === $entity && $s['is_active'])); ?>
  <div class="table-wrap border-b border-ink-100 dark:border-ink-800"><table class="table text-xs"><thead><tr><th><?= e($glabel) ?></th><?php foreach ($list as $s) echo '<th class="text-center" title="' . e($s['name']) . '">' . e(str_limit($s['name'], 12)) . '</th>'; ?></tr></thead><tbody>
    <?php foreach ($list as $from): ?><tr><td class="whitespace-nowrap font-medium"><?= e($from['name']) ?></td>
      <?php foreach ($list as $to): ?><td class="text-center"><?php if ($from['id'] !== $to['id']): ?><input type="checkbox" class="checkbox" name="t[<?= (int) $from['id'] ?>][]" value="<?= (int) $to['id'] ?>"<?= checked(isset($trans[$from['id']][$to['id']])) ?> aria-label="<?= e($from['name'] . ' to ' . $to['name']) ?>"><?php endif; ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endforeach; ?>
  <div class="flex justify-end p-4"><button class="btn-primary" type="submit" data-confirm="Replace all workflow transitions with this matrix?">Save transitions</button></div>
</form></div>
