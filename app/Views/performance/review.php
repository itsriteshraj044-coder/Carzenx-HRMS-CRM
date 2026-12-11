<?php echo page_header('Performance review', trim($r['first_name'] . ' ' . $r['last_name']) . ' · ' . $r['period_label'] . ' (' . fmt_date($r['period_start']) . ' – ' . fmt_date($r['period_end']) . ')', badge($r['status'])); ?>
<div class="grid gap-5 lg:grid-cols-3">
  <div class="space-y-5 lg:col-span-2">
    <div class="card"><div class="card-header"><h2 class="card-title">Self-assessment</h2><?= $r['self_rating'] ? '<span class="text-sm">Rating: <strong>' . e($r['self_rating']) . '</strong>/5</span>' : '' ?></div><div class="card-body">
      <?php if ($r['_self'] && $r['status'] === 'self_review'): ?>
        <form method="post" action="<?= e(url('/reviews/' . $r['id'])) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?><input type="hidden" name="stage" value="self">
          <?= form_field('self_assessment', ['label' => 'Achievements, challenges and development goals', 'type' => 'textarea', 'rows' => 6, 'required' => true, 'col' => 'full'], $r['self_assessment']) ?>
          <?= form_field('self_rating', ['label' => 'Self rating (1–5)', 'type' => 'decimal', 'required' => true]) ?>
          <button class="btn-primary" type="submit">Submit to manager</button></form>
      <?php else: ?><p class="whitespace-pre-line text-sm"><?= e($r['self_assessment'] ?: 'Not submitted yet.') ?></p><?php endif; ?>
    </div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Manager feedback</h2><?= $r['final_rating'] ? '<span class="text-sm">Final: <strong>' . e($r['final_rating']) . '</strong>/5</span>' : '' ?></div><div class="card-body">
      <?php if ($r['_mgr'] && !$r['_self'] && in_array($r['status'], ['manager_review', 'self_review'], true)): ?>
        <form method="post" action="<?= e(url('/reviews/' . $r['id'])) ?>" data-ajax data-on-success="reload" class="form-grid"><?= csrf_field() ?><input type="hidden" name="stage" value="manager">
          <?= form_field('manager_feedback', ['label' => 'Feedback', 'type' => 'textarea', 'rows' => 6, 'required' => true], $r['manager_feedback']) ?>
          <?= form_field('manager_rating', ['label' => 'Manager rating (1–5)', 'type' => 'decimal', 'required' => true]) ?>
          <?= form_field('final_rating', ['label' => 'Final rating (1–5)', 'type' => 'decimal', 'required' => true]) ?>
          <?= form_field('incentive_eligible', ['label' => 'Eligible for performance incentive', 'type' => 'bool']) ?>
          <div class="sm:col-span-2"><button class="btn-primary" type="submit" data-confirm="Complete this review? The employee will be notified.">Complete review</button></div></form>
      <?php else: ?><p class="whitespace-pre-line text-sm"><?= e($r['manager_feedback'] ?: 'Pending.') ?></p>
        <?php if ($r['status'] === 'completed'): ?><p class="mt-3 text-sm">Incentive eligible: <strong><?= $r['incentive_eligible'] ? 'Yes' : 'No' ?></strong></p><?php endif; ?><?php endif; ?>
    </div></div>
  </div>
  <div class="card"><div class="card-header"><h2 class="card-title">Performance in period (live)</h2></div><div class="card-body space-y-2 text-sm">
    <?php foreach ($metrics as [$l, $v]): ?><div class="flex justify-between"><span class="text-muted"><?= e($l) ?></span><strong><?= e($v) ?></strong></div><?php endforeach; ?>
  </div></div>
</div>
