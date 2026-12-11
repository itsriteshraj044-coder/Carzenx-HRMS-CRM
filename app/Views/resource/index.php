<?php
/** @var App\Resources\Resource $r */
use App\Core\Request;
$crumbs = [$r->title => null];
$actions = '';
if (can($r->permMap['export'] ?? $r->perm . '.export') || can('reports.export')) $actions .= export_menu('/' . $r->slug . '/export');
if ($r->can('create')) $actions .= btn_link('New ' . $r->singular, '/' . $r->slug . '/create', 'plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'New ' . $r->singular]);
echo page_header($r->title, $r->description, $actions);
$filters = $r->filterFields();
$listCols = $r->listFields();
$hasQuery = Request::str('q') !== '';
foreach ($filters as $fn => $ff) if (Request::str($fn) !== '' || Request::str($fn . '_from') !== '' || Request::str($fn . '_to') !== '') $hasQuery = true;
?>
<div class="card">
  <form method="get" class="flex flex-col gap-2 border-b border-ink-100 p-3 sm:flex-row sm:flex-wrap sm:items-center dark:border-ink-800">
    <?php if ($r->searchable): ?>
    <div class="relative sm:w-72"><span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-ink-400"><?= icon('search') ?></span>
      <input type="search" name="q" value="<?= e(Request::str('q')) ?>" placeholder="Search <?= e(strtolower($r->title)) ?>…" class="input pl-9" aria-label="Search"></div>
    <?php endif; ?>
    <?php foreach ($filters as $name => $f): ?>
      <?php if (in_array($f['type'] ?? '', ['date', 'datetime'], true)): ?>
        <div class="flex items-center gap-1"><input type="date" name="<?= e($name) ?>_from" value="<?= e(Request::str($name . '_from')) ?>" class="input sm:w-40" aria-label="<?= e($f['label']) ?> from"><span class="text-ink-400">–</span><input type="date" name="<?= e($name) ?>_to" value="<?= e(Request::str($name . '_to')) ?>" class="input sm:w-40" aria-label="<?= e($f['label']) ?> to"></div>
      <?php else: ?>
        <select name="<?= e($name) ?>" class="input sm:w-48" data-autosubmit aria-label="<?= e($f['label']) ?>">
          <?= options(($f['type'] ?? '') === 'bool' ? ['1' => 'Yes', '0' => 'No'] : $r->options($f), Request::str($name), 'All: ' . strtolower($f['label'])) ?>
        </select>
      <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($r->searchable || $filters): ?>
    <div class="flex gap-2"><button class="btn-secondary" type="submit"><?= icon('filter') ?>Apply</button>
    <?php if ($hasQuery): ?><a href="<?= e(url('/' . $r->slug)) ?>" class="btn-ghost">Clear</a><?php endif; ?></div>
    <?php endif; ?>
  </form>
  <?php
  $cols = [];
  foreach ($listCols as $name => $f) $cols[$name] = [sort_link($name, $f['label']), fn($row) => $r->display($name, $row)];
  $empty = empty_state($hasQuery ? 'No matching records' : 'No ' . strtolower($r->title) . ' yet', $hasQuery ? 'Try changing your search or filters.' : 'Create the first ' . strtolower($r->singular) . ' to get started.', $r->icon,
      !$hasQuery && $r->can('create') ? btn_link('New ' . $r->singular, '/' . $r->slug . '/create', 'plus', 'btn-primary') : '');
  echo data_table($rows, $cols, fn($row) => '/' . $r->slug . '/' . $row['id'], 'tbl-' . $r->slug, $empty);
  if ($rows) echo pagination($total, $page, $per);
  ?>
</div>
