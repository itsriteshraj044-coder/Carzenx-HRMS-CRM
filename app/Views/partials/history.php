<div class="card"><div class="card-header"><h2 class="card-title">Change history</h2></div><div class="card-body">
<?php foreach ($history as $h): ?>
  <div class="timeline-item"><span class="timeline-dot"></span>
    <div class="text-sm"><span class="font-semibold"><?= e($h['user_name'] ?? 'System') ?></span> · <?= e(humanize($h['action'])) ?></div>
    <div class="text-xs text-ink-500"><?= e(fmt_datetime($h['created_at'])) ?></div>
    <?php if (!empty($h['new_values'])): $n = json_decode($h['new_values'], true) ?: []; ?>
      <div class="mt-1 break-words text-xs text-ink-600 dark:text-ink-300"><?= e(str_limit(implode(', ', array_map(fn($k, $v) => humanize((string) $k) . ': ' . (is_scalar($v) ? $v : '…'), array_keys($n), $n)), 220)) ?></div>
    <?php endif; ?>
    <?php if (!empty($h['note'])): ?><div class="mt-1 text-xs italic text-ink-500"><?= e($h['note']) ?></div><?php endif; ?>
  </div>
<?php endforeach; ?>
</div></div>
