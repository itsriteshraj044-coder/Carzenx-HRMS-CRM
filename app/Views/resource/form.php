<?php
/** @var App\Resources\Resource $r */
$isEdit = $row !== null;
$action = url('/' . $r->slug . ($isEdit ? '/' . $row['id'] : ''));
$fields = $r->formFields($row);
$hasFile = (bool) array_filter($fields, fn($f) => $f['type'] === 'file');
if (empty($partial)) {
    $crumbs = [$r->title => '/' . $r->slug];
    if ($isEdit) $crumbs[$r->label($row)] = '/' . $r->slug . '/' . $row['id'];
    $crumbs[$isEdit ? 'Edit' : 'New'] = null;
    echo page_header($title);
    echo '<div class="card max-w-4xl"><div class="card-body">';
}
?>
<form method="post" action="<?= e($action) ?>" data-ajax <?= $hasFile ? 'enctype="multipart/form-data"' : '' ?> novalidate>
  <?= csrf_field() ?>
  <div class="form-grid">
    <?php foreach ($fields as $name => $f):
      if (!empty($f['section'])) echo '<div class="form-section">' . e($f['section']) . '</div>';
      if ($isEdit && !empty($f['readonly_on_edit'])) { echo '<div><span class="label">' . e($f['label']) . '</span><div class="py-2 text-sm font-medium">' . $r->display($name, $row) . '</div></div>'; continue; }
      $val = $f['type'] === 'secret' ? ($row[$name . '_last4'] ?? null) : ($row[$name] ?? (isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : ($f['default'] ?? null)));
      echo form_field($name, $f, $val, $f['type'] === 'relation' ? $r->options($f, $row, $name) : []);
    endforeach; ?>
  </div>
  <div class="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4 dark:border-ink-800">
    <?php if (empty($partial)): ?><a href="<?= e(url('/' . $r->slug . ($isEdit ? '/' . $row['id'] : ''))) ?>" class="btn-secondary">Cancel</a><?php else: ?><button type="button" class="btn-secondary" data-slideover-close>Cancel</button><?php endif; ?>
    <button type="submit" class="btn-primary"><?= icon('check') ?><?= $isEdit ? 'Save changes' : 'Create ' . e(strtolower($r->singular)) ?></button>
  </div>
</form>
<?php if (empty($partial)) echo '</div></div>'; ?>
