<?php
/** Generic list page. @var string $title, $subtitle, $actions (html), $tabs (html), $filters (html), $body (html), $before (html) */
echo page_header($title, $subtitle ?? '', $actions ?? '');
echo $before ?? '';
if (!empty($tabs)) echo '<div class="mb-4 flex gap-5 overflow-x-auto border-b border-ink-100 dark:border-ink-800">' . $tabs . '</div>';
?>
<div class="card">
  <?php if (!empty($filters)): ?><form method="get" class="flex flex-col gap-2 border-b border-ink-100 p-3 sm:flex-row sm:flex-wrap sm:items-center dark:border-ink-800"><?= $filters ?><div class="flex gap-2"><button class="btn-secondary" type="submit"><?= icon('filter') ?>Apply</button><a class="btn-ghost" href="<?= e(url(App\Core\Request::path())) ?>">Clear</a></div></form><?php endif; ?>
  <?= $body ?>
</div>
<?= $after ?? '' ?>
