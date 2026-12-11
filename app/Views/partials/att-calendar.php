<?php
/** @var array $calendar date => [status, a, holiday] @var string $month */
$tone = ['present' => 'bg-emerald-500', 'on_duty' => 'bg-emerald-500', 'half_day' => 'bg-amber-500', 'absent' => 'bg-red-500', 'leave' => 'bg-sky-500', 'holiday' => 'bg-violet-500', 'weekly_off' => 'bg-ink-300'];
$first = (int) date('w', strtotime($month . '-01'));
?>
<div class="cal-grid mb-1 text-center text-[0.68rem] font-semibold uppercase text-ink-400"><?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d) echo '<div>' . $d . '</div>'; ?></div>
<div class="cal-grid">
  <?php for ($i = 0; $i < $first; $i++) echo '<div></div>'; ?>
  <?php foreach ($calendar as $d => $c): $st = $c['status']; $a = $c['a']; ?>
    <div class="cal-cell <?= $d === date('Y-m-d') ? 'ring-2 ring-brand-500' : '' ?>" title="<?= e(humanize($st) . ($c['holiday'] ? ': ' . $c['holiday'] : '')) ?>">
      <div class="flex items-center justify-between"><span class="font-semibold"><?= (int) substr($d, 8) ?></span><?php if ($st): ?><span class="h-2 w-2 rounded-full <?= $tone[$st] ?? 'bg-ink-300' ?>"></span><?php endif; ?></div>
      <div class="mt-1 hidden leading-tight sm:block">
        <?php if ($a && $a['check_in_at']): ?><div><?= e(fmt_time($a['check_in_at'])) ?></div><div class="text-ink-500"><?= e(fmt_time($a['check_out_at'])) ?></div>
        <?php elseif ($st): ?><div class="text-ink-500"><?= e($c['holiday'] ?? humanize($st)) ?></div><?php endif; ?>
        <?php if ($a && (int) $a['late_minutes'] > 0): ?><div class="text-amber-600">Late <?= (int) $a['late_minutes'] ?>m</div><?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<div class="mt-3 flex flex-wrap gap-3 text-xs text-ink-500">
  <?php foreach (['present' => 'Present', 'half_day' => 'Half day', 'absent' => 'Absent', 'leave' => 'Leave', 'holiday' => 'Holiday', 'weekly_off' => 'Weekly off'] as $k => $l): ?>
    <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-full <?= $tone[$k] ?>"></span><?= $l ?></span>
  <?php endforeach; ?>
</div>
