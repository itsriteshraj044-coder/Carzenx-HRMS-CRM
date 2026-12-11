<?php
use App\Core\Money as M;
$q = '?from=' . urlencode($from) . '&to=' . urlencode($to);
echo page_header('Commission reconciliation', 'Expected lender commission vs receipts recorded · disbursed ' . fmt_date($from) . ' – ' . fmt_date($to), btn_link('Excel', '/finance/reconciliation' . $q . '&format=xlsx', 'file-spreadsheet') . btn_link('PDF', '/finance/reconciliation' . $q . '&format=pdf', 'file-down'));
?>
<form class="card mb-5 flex flex-wrap items-end gap-2 p-3"><div><label class="label" for="rf">From</label><input id="rf" type="date" class="input" name="from" value="<?= e($from) ?>"></div><div><label class="label" for="rt">To</label><input id="rt" type="date" class="input" name="to" value="<?= e($to) ?>"></div><button class="btn-secondary" type="submit">Apply</button></form>
<?php if ($missing): ?>
<div class="card mb-5 border-amber-200 dark:border-amber-500/30"><div class="card-header"><h2 class="card-title text-amber-800 dark:text-amber-200">Disbursed loans without a lender commission record (<?= count($missing) ?>)</h2></div>
  <?= data_table($missing, ['a' => ['Application', fn($r) => e($r['application_no'])], 'b' => ['Lender', fn($r) => e($r['bank'])], 'd' => ['Disbursed', fn($r) => e(fmt_date($r['disbursement_date']))], 'v' => ['Amount', fn($r) => e(money($r['disbursed_amount']))]], fn($r) => '/loans/' . $r['id'], 'miss') ?></div>
<?php endif; ?>
<div class="card mb-5"><div class="card-header"><h2 class="card-title">By lender</h2></div>
  <?= data_table(array_map(fn($k, $v) => $v + ['bank' => $k], array_keys($byBank), $byBank), [
      'b' => ['Lender', fn($r) => '<span class="font-semibold">' . e($r['bank']) . '</span>'], 'c' => ['Cases', fn($r) => $r['cases']], 'e' => ['Expected', fn($r) => e(money($r['expected']))], 'r' => ['Received', fn($r) => e(money($r['received']))],
      'd' => ['Difference', fn($r) => '<strong class="' . (M::cmp($r['expected'], $r['received']) > 0 ? 'text-red-600' : 'text-emerald-700') . '">' . e(money(M::sub($r['expected'], $r['received']))) . '</strong>'], 'a' => ['> 60 days unpaid', fn($r) => $r['aged'] ? badge('overdue', (string) $r['aged']) : '0'],
  ], null, 'bb', empty_state('No lender commissions in this period', '', 'scale')) ?></div>
<div class="card"><div class="card-header"><h2 class="card-title">Line items</h2></div>
  <?= data_table($rows, ['c' => ['Commission', fn($r) => e($r['commission_no']) . '<div class="text-xs text-ink-500">' . e($r['application_no'] . ' · ' . $r['bank']) . '</div>'], 'd' => ['Disbursed', fn($r) => e(fmt_date($r['disbursement_date']))],
      'e' => ['Expected', fn($r) => e(money($r['net_amount']))], 'r' => ['Received', fn($r) => e(money($r['received_amount']))], 'x' => ['Difference', fn($r) => e(money(M::sub($r['net_amount'], $r['received_amount'])))], 'a' => ['Age', fn($r) => (int) $r['age'] . ' d'], 's' => ['Status', fn($r) => badge($r['status'])]],
      fn($r) => '/commissions/' . $r['id'], 'recon') ?></div>
