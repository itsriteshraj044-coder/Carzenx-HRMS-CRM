<?php echo page_header('Lender comparison', 'Indicative matching against administrator-maintained lender criteria. This is not a lender approval or offer.'); ?>
<form method="get" class="card mb-5 grid gap-3 p-4 sm:grid-cols-4 lg:grid-cols-7">
  <?= form_field('loan_product_id', ['label' => 'Product', 'type' => 'select', 'required' => true], $d['loan_product_id'], $products) ?>
  <?= form_field('amount', ['label' => 'Loan amount (₹)', 'type' => 'money'], $d['amount']) ?>
  <?= form_field('tenure', ['label' => 'Tenure (months)', 'type' => 'int'], $d['tenure'] ?: '') ?>
  <?= form_field('income', ['label' => 'Monthly income (₹)', 'type' => 'money'], $d['income']) ?>
  <?= form_field('vehicle_value', ['label' => 'Vehicle value (₹)', 'type' => 'money'], $d['vehicle_value']) ?>
  <?= form_field('vehicle_year', ['label' => 'Vehicle year', 'type' => 'year'], $d['vehicle_year'] ?: '') ?>
  <?= form_field('employment_type', ['label' => 'Employment', 'type' => 'select'], $d['employment_type'], App\Resources\Resource::employmentTypes()) ?>
  <div class="flex items-end sm:col-span-4 lg:col-span-7"><button class="btn-primary" type="submit"><?= icon('scale') ?>Compare</button></div>
</form>
<?php if ($d['loan_product_id']): ?>
<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
  <?php foreach ($results as $r): $ok = !$r['fails']; ?>
    <div class="card p-5 <?= $ok ? 'ring-1 ring-emerald-200 dark:ring-emerald-500/30' : 'opacity-80' ?>">
      <div class="flex items-start justify-between gap-2"><div><div class="font-semibold"><?= e($r['bank']) ?></div><div class="text-xs text-ink-500"><?= e(strtoupper($r['type'])) ?></div></div><?= $ok ? badge('active', 'Criteria match') : badge('pending', count($r['fails']) . ' gap(s)') ?></div>
      <div class="mt-4 grid grid-cols-2 gap-3 text-sm">
        <div><div class="text-xs text-ink-500">Indicative rate</div><div class="font-semibold"><?= $r['interest_min'] ? e($r['interest_min'] . '–' . $r['interest_max'] . '%') : '—' ?></div></div>
        <div><div class="text-xs text-ink-500">Indicative EMI from</div><div class="font-semibold"><?= $r['emi'] ? e(money($r['emi'])) : '—' ?></div></div>
        <div><div class="text-xs text-ink-500">Max LTV</div><div class="font-semibold"><?= $r['max_ltv_percent'] ? e((float) $r['max_ltv_percent'] . '%') : '—' ?></div></div>
        <div><div class="text-xs text-ink-500">Max tenure</div><div class="font-semibold"><?= $r['max_tenure_months'] ? e($r['max_tenure_months'] . ' mo') : '—' ?></div></div>
      </div>
      <?php if ($r['fails']): ?><ul class="mt-3 space-y-1 text-xs text-amber-700"><?php foreach ($r['fails'] as $f) echo '<li>• ' . e($f) . '</li>'; ?></ul><?php endif; ?>
      <?php if ($r['processing_fee_text']): ?><p class="mt-3 text-xs text-ink-500">Fee: <?= e($r['processing_fee_text']) ?></p><?php endif; ?>
      <?php if ($r['eligibility_notes']): ?><p class="mt-1 text-xs text-ink-500"><?= e($r['eligibility_notes']) ?></p><?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php if (!$results) echo '<div class="card">' . empty_state('No lender criteria for this product', 'Add lender products under Banks & NBFCs to enable comparison.', 'landmark') . '</div>'; ?>
<p class="mt-4 text-xs text-ink-500">Rates and criteria are indicative, maintained by Carzenx administrators, and subject to each lender's credit assessment.</p>
<?php endif; ?>
