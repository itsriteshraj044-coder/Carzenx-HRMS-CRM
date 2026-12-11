<?php
/**
 * Generic form page / slide-over.
 * @var string $title @var string $action @var array $fields name=>def @var array $values @var array $optionsMap name=>[v=>l]
 * Optional: $intro (html), $submit, $multipart, $back, $crumbs, $partial, $extra (html before buttons)
 */
$values ??= [];
$optionsMap ??= [];
$multipart ??= (bool) array_filter($fields, fn($f) => ($f['type'] ?? '') === 'file');
if (empty($partial)) {
    echo page_header($title, $subtitle ?? '');
    echo '<div class="card max-w-4xl"><div class="card-body">';
}
?>
<?= $intro ?? '' ?>
<form method="post" action="<?= e(url($action)) ?>" data-ajax <?= $multipart ? 'enctype="multipart/form-data"' : '' ?> novalidate <?= !empty($confirm) ? 'data-confirm="' . e($confirm) . '"' : '' ?>>
  <?= csrf_field() ?>
  <?php foreach ($hidden ?? [] as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
  <div class="form-grid">
    <?php foreach ($fields as $name => $f) {
        if (!empty($f['section'])) echo '<div class="form-section">' . e($f['section']) . '</div>';
        if (($f['type'] ?? '') === 'html') { echo '<div class="sm:col-span-2">' . $f['html'] . '</div>'; continue; }
        echo form_field($name, $f + ['type' => 'text'], $values[$name] ?? ($f['default'] ?? null), $optionsMap[$name] ?? []);
    } ?>
  </div>
  <?= $extra ?? '' ?>
  <div class="mt-6 flex justify-end gap-2 border-t border-ink-100 pt-4 dark:border-ink-800">
    <?php if (!empty($partial)): ?><button type="button" class="btn-secondary" data-slideover-close>Cancel</button>
    <?php elseif (!empty($back)): ?><a href="<?= e(url($back)) ?>" class="btn-secondary">Cancel</a><?php endif; ?>
    <button type="submit" class="<?= e($submitClass ?? 'btn-primary') ?>"><?= icon('check') ?><?= e($submit ?? 'Save') ?></button>
  </div>
</form>
<?php if (empty($partial)) echo '</div></div>'; ?>
