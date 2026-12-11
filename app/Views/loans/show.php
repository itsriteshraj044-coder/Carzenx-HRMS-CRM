<?php
use App\Services\LoanService;
$actions = '<a class="btn-secondary" href="' . e(tel_link($a['mobile'])) . '">' . icon('phone') . 'Call</a>' . btn_link('Customer 360°', '/customers/' . $a['customer_id'] . '/360', 'scan-eye');
if (can('loans.edit') && !$a['is_terminal']) $actions .= btn_link('Edit', '/loans/' . $a['id'] . '/edit', 'pencil');
echo page_header($a['customer'] . ' · ' . $a['product'], $a['application_no'] . ($a['lead_code'] ? ' · from lead ' . $a['lead_code'] : ''), $actions);
$mandMissing = count(array_filter($checklist, fn($c) => $c['is_mandatory'] && $c['doc_status'] !== 'verified'));
?>
<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
  <?= kpi_card('Stage', $a['stage'], 'git-branch', 'violet') ?>
  <?= kpi_card('Requested', money_short($a['requested_amount']), 'hand-coins') ?>
  <?= kpi_card('Sanctioned', $a['sanctioned_amount'] ? money_short($a['sanctioned_amount']) : '—', 'badge-check', 'sky', $a['interest_rate'] ? $a['interest_rate'] . '% · ' . $a['tenure_months'] . ' mo' : '') ?>
  <?= kpi_card('Disbursed', $a['disbursed_amount'] ? money_short($a['disbursed_amount']) : '—', 'banknote', 'green', $a['disbursement_date'] ? fmt_date($a['disbursement_date']) : '') ?>
  <?= kpi_card('Docs pending', (string) $mandMissing, 'folder-clock', $mandMissing ? 'amber' : 'green', 'mandatory, not verified') ?>
</div>

<div class="grid gap-5 xl:grid-cols-3">
  <div class="space-y-5 xl:col-span-2">
    <div class="card"><div class="card-header"><h2 class="card-title">Application</h2><?= stage_badge($a['stage'], $a['color']) ?></div><div class="card-body"><dl class="dl">
      <?php foreach ([['Customer', $a['customer'] . ' (' . $a['customer_code'] . ')'], ['Mobile', $a['mobile']], ['Email', $a['email']], ['Branch', $a['branch']], ['Sales owner', $a['sales_owner']], ['Processing executive', $a['processor']],
        ['Vehicle', trim($a['vehicle'] . ' ' . ($a['manufacturing_year'] ? '(' . $a['manufacturing_year'] . ')' : ''))], ['Registration', $a['registration_number']], ['Vehicle value', $a['vehicle_value'] ? money($a['vehicle_value']) : null],
        ['Requested tenure', $a['requested_tenure_months'] ? $a['requested_tenure_months'] . ' months' : null], ['EMI', $a['emi'] ? money($a['emi']) : null], ['Processing fee', $a['processing_fee'] !== null ? money($a['processing_fee']) : null],
        ['DSA', $a['dsa']], ['Dealer', $a['dealer']], ['Sanction date', fmt_date($a['sanction_date'])]] as [$k, $v]): ?>
        <div><dt><?= e($k) ?></dt><dd><?= e($v ?: '—') ?></dd></div>
      <?php endforeach; ?>
      <?php foreach (['rejection_reason' => 'Rejection reason', 'cancel_reason' => 'Cancellation reason', 'remarks' => 'Remarks'] as $k => $lbl): if ($a[$k]): ?><div class="sm:col-span-2 lg:col-span-3"><dt><?= $lbl ?></dt><dd class="whitespace-pre-line"><?= e($a[$k]) ?></dd></div><?php endif; endforeach; ?>
    </dl></div></div>

    <div class="card" id="submissions"><div class="card-header"><h2 class="card-title">Bank / NBFC submissions</h2><span class="text-xs text-ink-500">Lender decisions are recorded here, separately from internal stages.</span></div>
      <?php foreach ($submissions as $s): $next = []; ?>
        <div class="border-b border-ink-100 p-4 last:border-0 dark:border-ink-800">
          <div class="flex flex-wrap items-center justify-between gap-2"><div><span class="font-semibold"><?= e($s['bank']) ?></span><?= $s['bank_branch'] ? ' <span class="text-xs text-ink-500">· ' . e($s['bank_branch']) . '</span>' : '' ?><div class="text-xs text-ink-500">Submitted <?= e(fmt_datetime($s['submitted_at'])) ?><?= $s['bank_reference_no'] ? ' · Ref ' . e($s['bank_reference_no']) : '' ?></div></div><?= badge($s['status'], LoanService::SUB_STATUSES[$s['status']]) ?></div>
          <?php if ($s['sanctioned_amount']): ?><div class="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4"><div><span class="text-muted">Sanctioned</span><div class="font-semibold"><?= e(money($s['sanctioned_amount'])) ?></div></div><div><span class="text-muted">Rate / tenure</span><div class="font-semibold"><?= e($s['interest_rate'] . '% · ' . $s['tenure_months'] . ' mo') ?></div></div><div><span class="text-muted">EMI</span><div class="font-semibold"><?= e($s['emi'] ? money($s['emi']) : '—') ?></div></div><div><span class="text-muted">Confirmed</span><div class="font-semibold"><?= e(($s['lender_confirmation_ref'] ?? '—') . ($s['confirmed_name'] ? ' by ' . $s['confirmed_name'] : '')) ?></div></div></div><?php endif; ?>
          <?php if ($s['disbursed_amount']): ?><div class="mt-2 text-sm">Disbursed <strong><?= e(money($s['disbursed_amount'])) ?></strong> on <?= e(fmt_date($s['disbursement_date'])) ?><?= $s['disbursement_utr'] ? ' · UTR ' . e($s['disbursement_utr']) : '' ?></div><?php endif; ?>
          <?php if ($s['rejection_reason']): ?><div class="mt-2 text-sm text-red-700">Lender rejection: <?= e($s['rejection_reason']) ?></div><?php endif; ?>
          <?php if ($s['sanction_letter_file_id'] || $s['disbursement_proof_file_id']): ?><div class="mt-1 text-xs text-ink-500">Lender documents stored with submission history.</div><?php endif; ?>
          <?php if (can('loans.submit') && !in_array($s['status'], ['rejected', 'withdrawn', 'disbursed'], true)): ?>
          <details class="mt-3"><summary class="cursor-pointer text-sm font-semibold text-brand-700">Record lender update</summary>
            <form method="post" action="<?= e(url('/bank-submissions/' . $s['id'] . '/status')) ?>" data-ajax data-on-success="reload" enctype="multipart/form-data" class="mt-3 grid gap-3 sm:grid-cols-2"><?= csrf_field() ?>
              <?php $opts = array_intersect_key(LoanService::SUB_STATUSES, array_flip(match ($s['status']) { 'sanctioned' => ['disbursed', 'withdrawn'], default => ['under_review', 'additional_docs', 'sanctioned', 'rejected', 'withdrawn'] })); unset($opts[$s['status']]);
              if (!can('loans.approve')) unset($opts['sanctioned'], $opts['disbursed']); ?>
              <?= form_field('status', ['label' => 'New lender status', 'type' => 'select', 'required' => true], null, $opts) ?>
              <?= form_field('lender_confirmation_ref', ['label' => 'Lender confirmation reference', 'show_when' => 'status=sanctioned,disbursed', 'help' => 'Sanction letter no. / lender email ref / UTR — required']) ?>
              <?= form_field('bank_reference_no', ['label' => 'Lender application / LAN no.', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('sanctioned_amount', ['label' => 'Sanctioned amount (₹)', 'type' => 'money', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('interest_rate', ['label' => 'Interest rate (% p.a.)', 'type' => 'decimal', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('tenure_months', ['label' => 'Tenure (months)', 'type' => 'int', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('emi', ['label' => 'EMI (₹) — blank to calculate', 'type' => 'money', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('processing_fee', ['label' => 'Processing fee (₹)', 'type' => 'money', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('sanction_date', ['label' => 'Sanction date', 'type' => 'date', 'show_when' => 'status=sanctioned']) ?>
              <?= form_field('disbursed_amount', ['label' => 'Disbursed amount (₹)', 'type' => 'money', 'show_when' => 'status=disbursed']) ?>
              <?= form_field('disbursement_date', ['label' => 'Disbursement date', 'type' => 'date', 'show_when' => 'status=disbursed']) ?>
              <?= form_field('disbursement_utr', ['label' => 'UTR / transaction ref', 'show_when' => 'status=disbursed']) ?>
              <?= form_field('rejection_reason', ['label' => 'Lender rejection reason', 'show_when' => 'status=rejected']) ?>
              <?= form_field('file', ['label' => 'Sanction letter / disbursement proof (optional)', 'type' => 'file', 'show_when' => 'status=sanctioned,disbursed']) ?>
              <?= form_field('remarks', ['label' => 'Remarks', 'type' => 'textarea', 'rows' => 2]) ?>
              <div class="sm:col-span-2"><button class="btn-primary" type="submit" data-confirm="Record this lender update? Sanction and disbursement entries are audited.">Save lender update</button></div>
            </form></details>
          <?php endif; ?>
          <?php if ($s['status'] === 'disbursed' && can('commissions.calculate')): ?><div class="mt-3"><?= btn_link('Preview & calculate commissions', '/commissions/preview/' . $s['id'], 'calculator', 'btn-secondary btn-sm') ?></div><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$submissions) echo empty_state('Not yet submitted to any lender', 'Use the lender comparison to choose suitable lenders.', 'landmark', btn_link('Compare lenders', '/lenders/compare?loan_product_id=' . $a['loan_product_id'] . '&amount=' . $a['requested_amount'], 'scale')); ?>
      <?php if (can('loans.submit') && !$a['is_terminal']): ?>
        <form method="post" action="<?= e(url('/loans/' . $a['id'] . '/submissions')) ?>" data-ajax data-on-success="reload" class="grid gap-3 border-t border-ink-100 p-4 sm:grid-cols-4 dark:border-ink-800"><?= csrf_field() ?>
          <?= form_field('bank_partner_id', ['label' => 'Submit to lender', 'type' => 'select', 'required' => true], null, $banks) ?>
          <?= form_field('bank_branch_id', ['label' => 'Lender branch', 'type' => 'select'], null, $bankBranches) ?>
          <?= form_field('bank_reference_no', ['label' => 'Lender reference (if any)']) ?>
          <div class="flex items-end"><button class="btn-primary w-full" type="submit"><?= icon('send') ?>Record submission</button></div></form>
      <?php endif; ?>
    </div>

    <div class="card"><div class="card-header"><h2 class="card-title">Documents</h2><?= can('documents.upload') ? btn_link('Upload', '/documents/upload?loan_application_id=' . $a['id'], 'upload', 'btn-primary btn-sm', ['data-slideover' => '', 'data-title' => 'Upload document']) : '' ?></div>
      <?php if ($checklist): ?><div class="flex flex-wrap gap-2 border-b border-ink-100 p-4 dark:border-ink-800"><?php foreach ($checklist as $c): ?>
        <span class="chip <?= $c['doc_status'] === 'verified' ? 'border-emerald-300 text-emerald-700' : ($c['doc_status'] ? 'border-amber-300 text-amber-700' : ($c['is_mandatory'] ? 'border-red-300 text-red-700' : '')) ?>"><?= icon($c['doc_status'] === 'verified' ? 'circle-check' : ($c['doc_status'] ? 'clock' : 'circle-dashed'), 'h-3.5 w-3.5') ?><?= e($c['name']) ?><?= $c['is_mandatory'] ? '*' : '' ?></span>
      <?php endforeach; ?></div><?php endif; ?>
      <?= data_table($docs, [
        'type' => ['Document', fn($d) => e($d['type_name']) . ' <span class="text-xs text-ink-500">v' . (int) $d['version'] . '</span>' . ((int) $d['is_sensitive'] ? ' ' . badge('info', 'Sensitive') : '')],
        'status' => ['Status', fn($d) => badge($d['status']) . ($d['remarks'] ? '<div class="text-xs text-ink-500">' . e($d['remarks']) . '</div>' : '')],
        'exp' => ['Expiry', fn($d) => e(fmt_date($d['expiry_date']))],
        'act' => ['', fn($d) => '<div class="flex justify-end gap-1">' . (can('documents.download') ? '<a class="btn-ghost btn-sm" target="_blank" rel="noopener" href="' . e(url('/documents/' . $d['id'] . '/view')) . '">View</a>' : '')
            . (can('documents.verify') && $d['status'] === 'pending' ? post_button('Verify', '/documents/' . $d['id'] . '/review', 'btn-ghost btn-sm text-emerald-700', '', ['fields' => ['decision' => 'verified'], 'ajax' => true]) . post_button('Reject', '/documents/' . $d['id'] . '/review', 'btn-ghost btn-sm text-red-600', '', ['fields' => ['decision' => 'rejected'], 'ajax' => true, 'confirm' => 'Reject this document?', 'input' => 'remarks', 'required' => true]) : '') . '</div>'],
      ], null, 'ldocs', empty_state('No documents uploaded', '', 'folder')) ?>
    </div>

    <?php if ($commissions): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Commissions</h2></div>
      <?= data_table($commissions, ['p' => ['Party', fn($c) => e($c['party_name']) . '<div class="text-xs text-ink-500">' . e(humanize($c['party_type'])) . ' · ' . e($c['direction']) . '</div>'], 'g' => ['Gross', fn($c) => e(money($c['gross_amount']))], 'n' => ['Net', fn($c) => '<strong>' . e(money($c['net_amount'])) . '</strong>'], 's' => ['Status', fn($c) => badge($c['status'])]], fn($c) => '/commissions/' . $c['id']) ?></div>
    <?php endif; ?>
  </div>

  <div class="space-y-5">
    <?php if (can('loans.stage') && $transitions): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Move stage</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/loans/' . $a['id'] . '/stage')) ?>" data-ajax data-on-success="reload" enctype="multipart/form-data" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('stage_id', ['label' => 'Next stage', 'type' => 'select', 'required' => true, 'col' => 'full'], null, array_column($transitions, 'name', 'id')) ?>
        <?= form_field('remarks', ['label' => 'Remarks / rejection reason', 'type' => 'textarea', 'rows' => 2, 'col' => 'full']) ?>
        <?= form_field('file', ['label' => 'Supporting document (optional)', 'type' => 'file', 'col' => 'full']) ?>
        <button class="btn-primary w-full" type="submit">Update stage</button>
        <p class="text-xs text-ink-500">“Sanctioned” and “Disbursed” are set automatically when an authorised user records the lender's confirmation.</p></form></div></div>
    <?php endif; ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Stage history</h2></div><div class="card-body">
      <?php foreach ($history as $h): ?><div class="timeline-item"><span class="timeline-dot"></span><div class="text-sm font-semibold"><?= e(($h['from_name'] ? $h['from_name'] . ' → ' : '') . $h['to_name']) ?></div><div class="text-xs text-ink-500"><?= e(($h['by_name'] ?? 'System') . ' · ' . fmt_datetime($h['created_at'])) ?></div><?= $h['remarks'] ? '<div class="mt-1 text-xs">' . e($h['remarks']) . '</div>' : '' ?></div><?php endforeach; ?>
    </div></div>
    <?php if ($subHistory): ?><div class="card"><div class="card-header"><h2 class="card-title">Lender activity log</h2></div><div class="card-body space-y-2 text-xs">
      <?php foreach ($subHistory as $h): ?><div><span class="font-semibold"><?= e(LoanService::SUB_STATUSES[$h['to_status']] ?? $h['to_status']) ?></span> · <?= e(($h['by_name'] ?? '') . ' · ' . fmt_datetime($h['created_at'])) ?><?= $h['remarks'] ? '<div class="text-ink-600 dark:text-ink-300">' . e($h['remarks']) . '</div>' : '' ?></div><?php endforeach; ?></div></div><?php endif; ?>
  </div>
</div>
