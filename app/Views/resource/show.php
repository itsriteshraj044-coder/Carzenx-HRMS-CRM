<?php
/** @var App\Resources\Resource $r */
$crumbs = [$r->title => '/' . $r->slug, $r->label($row) => null];
$actions = '';
foreach ($r->actions($row) as $a) {
    if (!empty($a['perm']) && !can($a['perm'])) continue;
    $actions .= !empty($a['post'])
        ? post_button($a['label'], $a['url'], $a['class'] ?? 'btn-secondary', $a['icon'] ?? '', $a)
        : btn_link($a['label'], $a['url'], $a['icon'] ?? '', $a['class'] ?? 'btn-secondary', !empty($a['slideover']) ? ['data-slideover' => '', 'data-title' => $a['label']] : []);
}
if ($r->can('edit')) $actions .= btn_link('Edit', '/' . $r->slug . '/' . $row['id'] . '/edit', 'pencil', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Edit ' . $r->singular]);
if ($r->can('delete')) $actions .= post_button('Delete', '/' . $r->slug . '/' . $row['id'] . '/delete', 'btn-ghost text-red-600', 'trash-2', ['confirm' => 'This ' . strtolower($r->singular) . ' will be removed.', 'danger' => true]);
echo page_header($r->label($row), $r->singular, $actions);
$tabs = $r->tabs($row);
?>
<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-header"><h2 class="card-title">Details</h2></div><div class="card-body">
      <dl class="dl">
        <?php foreach ($r->fields() as $name => $f): if (($f['type'] ?? '') === 'file' || !empty($f['hide_show'])) continue; ?>
          <div class="<?= ($f['type'] ?? '') === 'textarea' ? 'sm:col-span-2 lg:col-span-3' : '' ?>"><dt><?= e($f['label']) ?></dt><dd><?= $r->display($name, $row) ?></dd></div>
        <?php endforeach; ?>
      </dl>
    </div></div>
    <?php foreach ($tabs as $tab): ?>
      <div class="card"><div class="card-header"><h2 class="card-title"><?= e($tab['title']) ?></h2><?= $tab['action'] ?? '' ?></div>
        <?php
        $cols = [];
        foreach ($tab['columns'] as $k => $label) $cols[$k] = [e($label), fn($x) => isset($tab['render'][$k]) ? $tab['render'][$k]($x) : e($x[$k] ?? '—')];
        echo data_table($tab['rows'], $cols, $tab['link'] ?? null, 'tab-' . md5($tab['title']), empty_state('No records yet', '', $tab['icon'] ?? 'inbox'));
        ?>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Record</h2></div><div class="card-body space-y-2 text-sm">
      <div class="flex justify-between gap-3"><span class="text-muted">Created</span><span><?= e(fmt_datetime($row['created_at'] ?? null)) ?></span></div>
      <div class="flex justify-between gap-3"><span class="text-muted">Last updated</span><span><?= e(fmt_datetime($row['updated_at'] ?? null)) ?></span></div>
    </div></div>
    <?php if ($history) echo App\Core\View::partial('partials/history', ['history' => $history]); ?>
  </div>
</div>
