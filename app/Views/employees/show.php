<?php
use App\Core\Crypto;
$name = trim($e['first_name'] . ' ' . $e['last_name']);
$canEdit = can('employees.edit');
$actions = '';
if ($canEdit) $actions .= btn_link('Edit', '/employees/' . $e['id'] . '/edit', 'pencil');
if (can('payroll.salary')) $actions .= btn_link('Salary structure', '/employees/' . $e['id'] . '/salary', 'indian-rupee', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Salary structure']);
if (can('recruitment.letters')) $actions .= btn_link('Generate letter', '/letters/generate?employee_id=' . $e['id'], 'file-signature', 'btn-secondary', ['data-slideover' => '', 'data-title' => 'Generate letter']);
?>
<div class="card mb-5 overflow-hidden">
  <div class="h-20 bg-gradient-to-r from-brand-700 via-brand-600 to-brand-400"></div>
  <div class="flex flex-col gap-4 px-5 pb-5 sm:flex-row sm:items-end sm:justify-between">
    <div class="-mt-10 flex items-end gap-4">
      <?php if ($e['photo_file_id']): ?><img src="<?= e(url('/files/photo/' . $e['id'])) ?>" alt="" class="h-20 w-20 rounded-2xl border-4 border-white object-cover dark:border-ink-900">
      <?php else: ?><span class="grid h-20 w-20 place-items-center rounded-2xl border-4 border-white bg-gradient-to-br from-brand-500 to-brand-800 text-2xl font-bold text-white dark:border-ink-900"><?= e(initials($name)) ?></span><?php endif; ?>
      <div class="pb-1"><h1 class="text-xl font-bold"><?= e($name) ?></h1>
        <div class="text-sm text-ink-500"><?= e($e['employee_code']) ?> · <?= e($e['designation'] ?? 'No designation') ?><?= $e['department'] ? ' · ' . e($e['department']) : '' ?></div></div>
    </div>
    <div class="flex flex-wrap items-center gap-2"><?= badge($e['status'], App\Controllers\EmployeeController::STATUSES[$e['status']] ?? null) ?><?= $actions ?></div>
  </div>
</div>

<div data-tabs class="mb-4 flex gap-5 overflow-x-auto border-b border-ink-100 dark:border-ink-800">
  <?php foreach (['overview' => 'Overview', 'profile' => 'Profile', 'documents' => 'Documents (' . count($docs) . ')', 'onboarding' => 'Onboarding', 'timeline' => 'Timeline'] + ($salary !== null ? ['salary' => 'Salary'] : []) as $k => $l): ?>
    <a href="#<?= $k ?>" class="tab <?= $k === 'overview' ? 'active' : '' ?>" data-tab="<?= $k ?>"><?= e($l) ?></a>
  <?php endforeach; ?>
</div>
<div>
<section data-tab-panel="overview" class="grid gap-5 xl:grid-cols-3">
  <div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Employment</h2></div><div class="card-body"><dl class="dl">
    <div><dt>Branch</dt><dd><?= e($e['branch'] ?? '—') ?></dd></div>
    <div><dt>Reporting manager</dt><dd><?= $e['reporting_manager_id'] ? '<a class="link" href="' . e(url('/employees/' . $e['reporting_manager_id'])) . '">' . e($e['manager_name']) . '</a>' : '—' ?></dd></div>
    <div><dt>Shift</dt><dd><?= e($e['shift_name'] ?? 'Default') ?></dd></div>
    <div><dt>Joining date</dt><dd><?= e(fmt_date($e['joining_date'])) ?></dd></div>
    <div><dt>Employment type</dt><dd><?= e(humanize($e['employment_type'])) ?> · <?= e(humanize($e['work_mode'])) ?></dd></div>
    <div><dt>Probation ends</dt><dd><?= e(fmt_date($e['probation_end_date'])) ?></dd></div>
    <div><dt>Confirmed on</dt><dd><?= e(fmt_date($e['confirmation_date'])) ?></dd></div>
    <div><dt>Exit date</dt><dd><?= e(fmt_date($e['exit_date'])) ?></dd></div>
    <div><dt>System login</dt><dd><?= $e['user_id'] ? e($e['login_email']) . ' ' . badge($e['login_status']) : '<span class="text-muted">No login</span>' ?></dd></div>
  </dl></div></div>
  <div class="space-y-5">
    <div class="card"><div class="card-header"><h2 class="card-title">This month</h2><a class="link text-xs" href="<?= e(url('/attendance/monthly?employee_id=' . $e['id'])) ?>">Calendar</a></div>
      <div class="grid grid-cols-2 gap-3 p-4 text-center">
        <?php foreach ([['Present', $attendance['present'] ?? 0], ['Half days', $attendance['half'] ?? 0], ['Late marks', $attendance['late'] ?? 0], ['Leave days', $attendance['leaves'] ?? 0]] as [$l, $v]): ?>
          <div class="rounded-lg bg-ink-50 p-3 dark:bg-ink-800"><div class="text-xl font-bold"><?= (int) $v ?></div><div class="text-xs text-ink-500"><?= e($l) ?></div></div>
        <?php endforeach; ?>
      </div></div>
    <?php if (!$e['user_id'] && can('users.create') && !$self): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Create system login</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/employees/' . $e['id'] . '/login')) ?>" data-ajax class="space-y-3"><?= csrf_field() ?>
        <?= form_field('email', ['label' => 'Login email', 'type' => 'email', 'required' => true, 'col' => 'full'], $e['work_email']) ?>
        <?= form_field('role_id', ['label' => 'Role', 'type' => 'select', 'required' => true, 'col' => 'full'], null, $roles) ?>
        <button class="btn-primary w-full" type="submit"><?= icon('key-round') ?>Create login</button></form>
      <?php if ($linkableUsers): ?>
      <div class="my-4 flex items-center gap-2 text-xs text-ink-400"><span class="h-px flex-1 bg-ink-100 dark:bg-ink-800"></span>or<span class="h-px flex-1 bg-ink-100 dark:bg-ink-800"></span></div>
      <form method="post" action="<?= e(url('/employees/' . $e['id'] . '/link-login')) ?>" data-ajax class="space-y-3"><?= csrf_field() ?>
        <?= form_field('user_id', ['label' => 'Link an existing login', 'type' => 'select', 'required' => true, 'col' => 'full', 'help' => 'For logins that already exist, e.g. the Super Admin. Their role stays the same.'], null, $linkableUsers) ?>
        <button class="btn-secondary w-full" type="submit"><?= icon('link') ?>Link login</button></form>
      <?php endif; ?></div></div>
    <?php endif; ?>
    <?php if (can('employees.lifecycle') && !$self): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Lifecycle action</h2></div><div class="card-body">
      <form method="post" action="<?= e(url('/employees/' . $e['id'] . '/lifecycle')) ?>" data-ajax data-on-success="reload" class="space-y-3"><?= csrf_field() ?>
        <?= form_field('action', ['label' => 'Action', 'type' => 'select', 'required' => true, 'col' => 'full', 'options' => ['start_probation' => 'Complete onboarding → probation', 'confirm' => 'Confirm employment', 'extend_probation' => 'Extend probation', 'promote' => 'Promotion / designation change', 'transfer' => 'Branch transfer', 'resign' => 'Record resignation', 'terminate' => 'Terminate', 'exit' => 'Complete exit (revoke access)', 'note' => 'Add a note']]) ?>
        <?= form_field('effective_date', ['label' => 'Effective date', 'type' => 'date', 'required' => true, 'col' => 'full'], date('Y-m-d')) ?>
        <?= form_field('months', ['label' => 'Extend by (months)', 'type' => 'int', 'col' => 'full', 'show_when' => 'action=extend_probation'], 1) ?>
        <?= form_field('designation_id', ['label' => 'New designation', 'type' => 'select', 'col' => 'full', 'show_when' => 'action=promote'], null, $designations) ?>
        <?= form_field('branch_id', ['label' => 'New branch', 'type' => 'select', 'col' => 'full', 'show_when' => 'action=transfer'], null, $branches) ?>
        <?= form_field('last_working_day', ['label' => 'Last working day', 'type' => 'date', 'col' => 'full', 'show_when' => 'action=resign,terminate']) ?>
        <?= form_field('notes', ['label' => 'Notes', 'type' => 'textarea', 'col' => 'full']) ?>
        <button class="btn-secondary w-full" type="submit" data-confirm="Apply this change to the employee record?">Apply</button></form></div></div>
    <?php endif; ?>
  </div>
</section>

<section data-tab-panel="profile" class="hidden grid gap-5 lg:grid-cols-2">
  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">Personal details</h2>
    <?php if (can('employees.sensitive') && !$reveal): ?><a class="btn-ghost btn-sm" href="<?= e(url('/employees/' . $e['id'] . '?reveal=1#profile')) ?>"><?= icon('eye') ?>Reveal PAN / bank (logged)</a><?php endif; ?></div>
  <div class="card-body"><dl class="dl">
    <?php foreach ([['Mobile', $e['mobile']], ['Alternate mobile', $e['alt_mobile']], ['Work email', $e['work_email']], ['Personal email', $e['personal_email']], ['Date of birth', fmt_date($e['dob'])], ['Gender', humanize($e['gender'])],
      ['Blood group', $e['blood_group']], ['Marital status', humanize($e['marital_status'])], ['Current address', $e['current_address']], ['Permanent address', $e['permanent_address']], ['City / State', trim(($e['city'] ?? '') . ', ' . ($e['state'] ?? ''), ', ')],
      ['Emergency contact', trim(($e['emergency_contact_name'] ?? '') . ' ' . ($e['emergency_contact_relation'] ? '(' . $e['emergency_contact_relation'] . ')' : '') . ' ' . ($e['emergency_contact_phone'] ?? ''))],
      ['PAN', $reveal ? (Crypto::decrypt($e['pan_enc']) ?? '—') : ($e['pan_last4'] ? '••••••' . $e['pan_last4'] : '—')],
      ['Bank', trim(($e['bank_name'] ?? '') . ' ' . ($reveal ? (Crypto::decrypt($e['bank_account_enc']) ?? '') : ($e['bank_account_last4'] ? '••••' . $e['bank_account_last4'] : '')) . ' ' . ($e['bank_ifsc'] ?? ''))],
      ['UAN', $e['uan']], ['ESI number', $e['esi_number']]] as [$l, $v]): ?>
      <div><dt><?= e($l) ?></dt><dd><?= e($v ?: '—') ?></dd></div>
    <?php endforeach; ?>
  </dl></div></div>
  <div class="card"><div class="card-header"><h2 class="card-title">Qualifications</h2></div>
    <?= data_table($quals, ['qualification' => ['Qualification', fn($q) => e($q['qualification'])], 'institution' => ['Institution', fn($q) => e($q['institution'] ?? '—')], 'passing_year' => ['Year', fn($q) => e($q['passing_year'] ?? '—')]], null, 'q', empty_state('No qualifications added', '', 'graduation-cap')) ?>
    <?php if ($canEdit): ?><form method="post" action="<?= e(url('/employees/' . $e['id'] . '/qualifications')) ?>" data-ajax data-on-success="reload" class="grid grid-cols-2 gap-2 border-t border-ink-100 p-3 dark:border-ink-800"><?= csrf_field() ?>
      <input class="input" name="qualification" placeholder="Qualification" required aria-label="Qualification"><input class="input" name="institution" placeholder="Institution" aria-label="Institution"><input class="input" name="passing_year" placeholder="Year" inputmode="numeric" aria-label="Year"><button class="btn-secondary" type="submit">Add</button></form><?php endif; ?>
  </div>
  <div class="card"><div class="card-header"><h2 class="card-title">Work experience</h2></div>
    <?= data_table($exp, ['company' => ['Company', fn($x) => e($x['company'])], 'designation' => ['Role', fn($x) => e($x['designation'] ?? '—')], 'period' => ['Period', fn($x) => e(fmt_date($x['from_date'], 'M Y') . ' – ' . fmt_date($x['to_date'], 'M Y'))]], null, 'x', empty_state('No previous experience added', '', 'briefcase')) ?>
    <?php if ($canEdit): ?><form method="post" action="<?= e(url('/employees/' . $e['id'] . '/experience')) ?>" data-ajax data-on-success="reload" class="grid grid-cols-2 gap-2 border-t border-ink-100 p-3 dark:border-ink-800"><?= csrf_field() ?>
      <input class="input" name="company" placeholder="Company" required aria-label="Company"><input class="input" name="designation" placeholder="Designation" aria-label="Designation"><input class="input" type="date" name="from_date" aria-label="From"><input class="input" type="date" name="to_date" aria-label="To"><button class="btn-secondary col-span-2" type="submit">Add</button></form><?php endif; ?>
  </div>
</section>

<section data-tab-panel="documents" class="hidden">
  <div class="card"><div class="card-header"><h2 class="card-title">Employment documents</h2>
    <?php if ($self || can('employees.documents')): ?><?= btn_link('Upload', '/employees/' . $e['id'] . '/documents/upload', 'upload', 'btn-primary btn-sm', ['data-slideover' => '', 'data-title' => 'Upload document']) ?><?php endif; ?></div>
    <?= data_table($docs, [
        'type' => ['Document', fn($d) => e($d['type_name']) . ($d['title'] ? '<div class="text-xs text-ink-500">' . e($d['title']) . '</div>' : '') . ((int) $d['is_sensitive'] ? ' ' . badge('info', 'Sensitive') : '')],
        'ver' => ['Version', fn($d) => 'v' . (int) $d['version']],
        'status' => ['Status', fn($d) => badge($d['status']) . ($d['remarks'] ? '<div class="text-xs text-ink-500">' . e($d['remarks']) . '</div>' : '')],
        'expiry' => ['Expiry', fn($d) => e(fmt_date($d['expiry_date']))],
        'act' => ['', fn($d) => '<div class="flex justify-end gap-1"><a class="btn-ghost btn-sm" target="_blank" rel="noopener" href="' . e(url('/employee-documents/' . $d['id'] . '/view')) . '">View</a>'
            . (can('employees.documents') && $d['status'] === 'pending' ? post_button('Verify', '/employee-documents/' . $d['id'] . '/verify', 'btn-ghost btn-sm text-emerald-700', '', ['fields' => ['decision' => 'verified'], 'ajax' => true])
            . post_button('Reject', '/employee-documents/' . $d['id'] . '/verify', 'btn-ghost btn-sm text-red-600', '', ['fields' => ['decision' => 'rejected'], 'ajax' => true, 'confirm' => 'Reject this document?', 'input' => 'remarks', 'input_label' => 'Reason', 'required' => true]) : '') . '</div>'],
    ], null, 'docs', empty_state('No documents uploaded', 'Upload appointment letter, ID proofs and agreements.', 'folder-lock')) ?>
    <?php if ($letters): ?><div class="border-t border-ink-100 p-4 text-sm dark:border-ink-800"><div class="mb-2 font-semibold">Generated letters</div>
      <?php foreach ($letters as $l): ?><a class="link mr-4" href="<?= e(url('/letters/' . $l['id'] . '/download')) ?>"><?= e(humanize($l['type'])) ?> · <?= e($l['letter_no']) ?></a><?php endforeach; ?></div><?php endif; ?>
  </div>
</section>

<section data-tab-panel="onboarding" class="hidden">
  <div class="card"><div class="card-header"><h2 class="card-title">Onboarding checklist</h2>
    <?php $done = count(array_filter($onboarding, fn($o) => $o['status'] !== 'pending')); ?><span class="text-sm text-ink-500"><?= $done ?> / <?= count($onboarding) ?> complete</span></div>
    <ul class="divide-y divide-ink-100 dark:divide-ink-800">
      <?php foreach ($onboarding as $o): ?>
        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
          <div class="flex items-center gap-3"><?= $o['status'] === 'done' ? icon('circle-check', 'h-5 w-5 text-emerald-600') : ($o['status'] === 'not_applicable' ? icon('circle-minus', 'h-5 w-5 text-ink-400') : icon('circle', 'h-5 w-5 text-ink-300')) ?>
            <span><span class="text-sm font-medium"><?= e($o['title']) ?></span><span class="block text-xs text-ink-500"><?= e(humanize($o['category'])) ?><?= $o['completed_at'] ? ' · ' . e(fmt_date($o['completed_at'])) : '' ?></span></span></div>
          <?php if ($canEdit): ?><form method="post" action="<?= e(url('/employees/' . $e['id'] . '/onboarding/' . $o['item_id'])) ?>" data-ajax data-on-success="reload"><?= csrf_field() ?>
            <select name="status" class="input py-1.5 text-xs" data-autosubmit aria-label="Status"><?= options(['pending' => 'Pending', 'done' => 'Done', 'not_applicable' => 'N/A'], $o['status']) ?></select></form><?php endif; ?>
        </li>
      <?php endforeach; ?>
      <?php if (!$onboarding): ?><li><?= empty_state('No checklist items', 'Configure onboarding items in Organization.', 'list-checks') ?></li><?php endif; ?>
    </ul></div>
</section>

<section data-tab-panel="timeline" class="hidden">
  <div class="card"><div class="card-header"><h2 class="card-title">Employee timeline</h2></div><div class="card-body">
    <?php foreach ($events as $ev): ?>
      <div class="timeline-item"><span class="timeline-dot"></span>
        <div class="text-sm font-semibold"><?= e($ev['title']) ?></div>
        <div class="text-xs text-ink-500"><?= e(fmt_date($ev['effective_date'] ?? $ev['created_at'])) ?> · <?= e($ev['by_name'] ?? 'System') ?></div>
        <?php if ($ev['from_value'] || $ev['to_value']): ?><div class="mt-1 text-xs"><?= e($ev['from_value'] ?? '—') ?> → <strong><?= e($ev['to_value'] ?? '—') ?></strong></div><?php endif; ?>
        <?php if ($ev['details']): ?><div class="mt-1 text-sm text-ink-600 dark:text-ink-300"><?= nl2br(e($ev['details'])) ?></div><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if (!$events) echo empty_state('No events yet', '', 'history'); ?>
  </div></div>
</section>

<?php if ($salary !== null): ?>
<section data-tab-panel="salary" class="hidden">
  <div class="card"><div class="card-header"><h2 class="card-title">Salary structures (monthly)</h2><?= can('payroll.salary') ? btn_link('Revise salary', '/employees/' . $e['id'] . '/salary', 'plus', 'btn-primary btn-sm', ['data-slideover' => '', 'data-title' => 'Salary structure']) : '' ?></div>
    <?= data_table($salary, [
        'from' => ['Effective', fn($s) => e(fmt_date($s['effective_from'])) . ' – ' . e($s['effective_to'] ? fmt_date($s['effective_to']) : 'current')],
        'basic' => ['Basic', fn($s) => e(money($s['basic']))], 'hra' => ['HRA', fn($s) => e(money($s['hra']))],
        'gross' => ['Monthly gross', fn($s) => '<strong>' . e(money(App\Core\Money::add($s['basic'], $s['hra'], $s['conveyance'], $s['special_allowance'], $s['other_earnings']))) . '</strong>'],
        'ctc' => ['Annual CTC', fn($s) => $s['ctc_annual'] ? e(money($s['ctc_annual'])) : '—'],
        'flags' => ['Statutory', fn($s) => implode(' ', array_filter([(int) $s['pf_applicable'] ? badge('info', 'PF') : '', (int) $s['esi_applicable'] ? badge('info', 'ESI') : '', (int) $s['pt_applicable'] ? badge('info', 'PT') : '']))],
        'status' => ['Status', fn($s) => badge($s['status'] === 'active' ? 'active' : 'gray', humanize($s['status']))],
    ], null, 'sal', empty_state('No salary structure', 'Add a salary structure before running payroll.', 'indian-rupee')) ?>
  </div>
</section>
<?php endif; ?>
</div>
