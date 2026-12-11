<?php
use App\Core\View;
echo page_header('My attendance', 'Times are recorded by the server (Asia/Kolkata).');
$needGps = (int) $policy['require_gps'] === 1 || (int) $policy['geofence_enabled'] === 1;
$prev = date('Y-m', strtotime($month . '-01 -1 month'));
$next = date('Y-m', strtotime($month . '-01 +1 month'));
?>
<div class="grid gap-5 lg:grid-cols-3">
  <div class="card overflow-hidden lg:col-span-1">
    <div class="bg-gradient-to-br from-brand-700 to-brand-500 p-5 text-white">
      <div class="text-sm opacity-80"><?= e(date('l, d M Y')) ?></div>
      <div class="mt-1 text-3xl font-bold tabular-nums"><?= e(date('h:i A')) ?></div>
      <div class="mt-2 text-sm opacity-90"><?= $shift ? e($shift['name'] . ' · ' . substr($shift['start_time'], 0, 5) . '–' . substr($shift['end_time'], 0, 5)) : 'No shift assigned' ?></div>
    </div>
    <div class="card-body space-y-4">
      <div class="grid grid-cols-3 gap-2 text-center text-sm">
        <div class="rounded-lg bg-ink-50 p-2 dark:bg-ink-800"><div class="text-xs text-ink-500">In</div><div class="font-semibold"><?= e(fmt_time($today['check_in_at'] ?? null)) ?></div></div>
        <div class="rounded-lg bg-ink-50 p-2 dark:bg-ink-800"><div class="text-xs text-ink-500">Out</div><div class="font-semibold"><?= e(fmt_time($today['check_out_at'] ?? null)) ?></div></div>
        <div class="rounded-lg bg-ink-50 p-2 dark:bg-ink-800"><div class="text-xs text-ink-500">Worked</div><div class="font-semibold"><?= e($today && $today['worked_minutes'] ? minutes_to_hm((int) $today['worked_minutes']) : '—') ?></div></div>
      </div>
      <?php if ($today && $today['status'] === 'leave'): ?>
        <div class="rounded-lg bg-sky-50 p-3 text-sm text-sky-800 dark:bg-sky-500/10 dark:text-sky-200">You are on approved leave today.</div>
      <?php elseif (!$today || !$today['check_in_at']): ?>
        <?php if (!(int) $policy['allow_self_checkin']): ?><p class="text-sm text-ink-500">Self check-in is disabled by your attendance policy. Your manager records attendance.</p>
        <?php else: ?>
        <form method="post" action="<?= e(url('/me/attendance/check-in')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
          <input type="hidden" name="lat"><input type="hidden" name="lng">
          <div class="grid grid-cols-3 gap-2" role="radiogroup" aria-label="Work mode">
            <?php foreach (['office' => ['Office', 'building-2', true], 'field' => ['Field', 'map-pin', (int) $policy['allow_field']], 'wfh' => ['WFH', 'house', (int) $policy['allow_wfh']]] as $k => [$l, $ic, $ok]): if (!$ok) continue; ?>
              <label class="flex cursor-pointer flex-col items-center gap-1 rounded-lg border border-ink-200 p-2 text-xs font-medium has-[:checked]:border-brand-600 has-[:checked]:bg-brand-50 dark:border-ink-700 dark:has-[:checked]:bg-brand-500/10">
                <input type="radio" name="mode" value="<?= $k ?>" class="sr-only" <?= $k === 'office' ? 'checked' : '' ?>><?= icon($ic, 'h-5 w-5') ?><?= $l ?></label>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="btn-primary h-14 w-full text-base" data-geo-submit data-geo-required="<?= (int) $policy['require_gps'] ?>"><?= icon('fingerprint', 'h-5 w-5') ?>Check in</button>
          <?php if ($needGps): ?><p class="text-center text-xs text-ink-500"><?= icon('map-pin', 'inline h-3 w-3') ?> Your location is read once at check-in. No continuous tracking.</p><?php endif; ?>
        </form>
        <?php endif; ?>
      <?php elseif (!$today['check_out_at']): ?>
        <form method="post" action="<?= e(url('/me/attendance/break')) ?>" data-ajax data-on-success="reload"><?= csrf_field() ?>
          <button class="btn-secondary w-full" type="submit"><?= icon($onBreak ? 'play' : 'coffee') ?><?= $onBreak ? 'End break' : 'Start break' ?></button></form>
        <form method="post" action="<?= e(url('/me/attendance/check-out')) ?>" data-ajax data-on-success="reload"><?= csrf_field() ?>
          <input type="hidden" name="lat"><input type="hidden" name="lng">
          <button type="submit" class="btn-danger h-14 w-full text-base" data-geo-submit data-geo-required="<?= (int) $policy['require_gps'] ?>"><?= icon('log-out', 'h-5 w-5') ?>Check out</button></form>
      <?php else: ?>
        <div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-200"><?= icon('circle-check', 'inline h-4 w-4') ?> Day complete · <?= e(humanize($today['status'])) ?></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card lg:col-span-2">
    <div class="card-header"><h2 class="card-title"><?= e(date('F Y', strtotime($month . '-01'))) ?></h2>
      <div class="flex gap-1"><a class="btn-ghost btn-sm" href="?month=<?= e($prev) ?>" aria-label="Previous month"><?= icon('chevron-left') ?></a><a class="btn-ghost btn-sm" href="?month=<?= e($next) ?>" aria-label="Next month"><?= icon('chevron-right') ?></a></div></div>
    <div class="card-body"><?= View::partial('partials/att-calendar', ['calendar' => $calendar, 'month' => $month]) ?></div>
  </div>

  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">My correction requests</h2></div>
    <?= data_table($corrections, ['date' => ['Date', fn($c) => e(fmt_date($c['date']))], 'req' => ['Requested', fn($c) => e(fmt_time($c['requested_check_in']) . ' – ' . fmt_time($c['requested_check_out']) . ' · ' . humanize($c['requested_status']))],
        'status' => ['Status', fn($c) => badge($c['status']) . ($c['review_remarks'] ? '<div class="text-xs text-ink-500">' . e($c['review_remarks']) . '</div>' : '')]], null, 'mc', empty_state('No correction requests', '', 'pencil-line')) ?>
  </div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">Request a correction</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/me/attendance/correction')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('date', ['label' => 'Date', 'type' => 'date', 'required' => true, 'col' => 'full', 'attrs' => ['max' => date('Y-m-d')]]) ?>
        <div class="grid grid-cols-2 gap-2"><?= form_field('requested_check_in', ['label' => 'Check-in', 'type' => 'time']) ?><?= form_field('requested_check_out', ['label' => 'Check-out', 'type' => 'time']) ?></div>
        <?= form_field('requested_status', ['label' => 'Mark as', 'type' => 'select', 'required' => true, 'col' => 'full', 'options' => ['present' => 'Present', 'half_day' => 'Half day', 'on_duty' => 'On duty (official work)']], 'present') ?>
        <?= form_field('reason', ['label' => 'Reason', 'type' => 'textarea', 'required' => true, 'col' => 'full', 'rows' => 2]) ?>
        <button class="btn-secondary w-full" type="submit">Submit request</button></form></div></div>
    <div class="card"><div class="card-header"><h2 class="card-title">Request a shift change</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/me/shift-request')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('to_shift_id', ['label' => 'Requested shift', 'type' => 'select', 'required' => true, 'col' => 'full'], null, $shifts) ?>
        <div class="grid grid-cols-2 gap-2"><?= form_field('date_from', ['label' => 'From', 'type' => 'date', 'required' => true]) ?><?= form_field('date_to', ['label' => 'To (optional)', 'type' => 'date']) ?></div>
        <?= form_field('reason', ['label' => 'Reason', 'type' => 'textarea', 'required' => true, 'col' => 'full', 'rows' => 2]) ?>
        <button class="btn-secondary w-full" type="submit">Submit request</button></form></div></div>
  </div>
</div>
