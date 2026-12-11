<?php
use App\Core\View;
$name = trim($emp['first_name'] . ' ' . $emp['last_name']);
echo page_header('Monthly attendance', $name . ' · ' . $emp['employee_code']);
$prev = date('Y-m', strtotime($month . '-01 -1 month'));
$next = date('Y-m', strtotime($month . '-01 +1 month'));
?>
<form method="get" class="card mb-5 flex flex-col gap-2 p-3 sm:flex-row sm:items-center">
  <select name="employee_id" class="input sm:w-80" data-autosubmit aria-label="Employee"><?= options($employees, $emp['id']) ?></select>
  <input type="month" name="month" value="<?= e($month) ?>" class="input sm:w-44" data-autosubmit aria-label="Month">
</form>
<div class="grid gap-5 lg:grid-cols-4">
  <div class="card lg:col-span-3"><div class="card-header"><h2 class="card-title"><?= e(date('F Y', strtotime($month . '-01'))) ?></h2>
    <div class="flex gap-1"><a class="btn-ghost btn-sm" href="?employee_id=<?= (int) $emp['id'] ?>&month=<?= e($prev) ?>" aria-label="Previous"><?= icon('chevron-left') ?></a><a class="btn-ghost btn-sm" href="?employee_id=<?= (int) $emp['id'] ?>&month=<?= e($next) ?>" aria-label="Next"><?= icon('chevron-right') ?></a></div></div>
    <div class="card-body"><?= View::partial('partials/att-calendar', ['calendar' => $calendar, 'month' => $month]) ?></div></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Payroll summary</h2></div><div class="card-body space-y-2 text-sm">
    <?php foreach ([['Days in month', $summary['days_in_month']], ['Present', $summary['present']], ['Half days', $summary['half_days']], ['Paid leave', $summary['leave_paid']], ['Unpaid leave', $summary['leave_unpaid']], ['Holidays', $summary['holidays']], ['Weekly offs', $summary['weekly_offs']], ['Absent', $summary['absent']], ['Loss of pay', $summary['lop']], ['Paid days', $summary['paid_days']], ['Overtime', minutes_to_hm((int) $summary['overtime_minutes'])]] as [$l, $v]): ?>
      <div class="flex justify-between"><span class="text-muted"><?= e($l) ?></span><span class="font-semibold tabular-nums"><?= e($v) ?></span></div>
    <?php endforeach; ?>
    <p class="pt-2 text-xs text-ink-500">Days not yet elapsed are counted as absent until attendance is recorded.</p>
  </div></div>
</div>
