<?php $allOk = !array_filter($checks, fn($c) => $c[3] && !$c[1]); ?>
<div class="mb-6">
  <span class="badge badge-blue mb-3">Installation · Step 2 of 2</span>
  <h1 class="text-2xl font-bold">Install Carzenx Business Suite</h1>
  <p class="mt-2 text-sm text-ink-500">Use the MySQL database and user you created in Hostinger hPanel. The database should be empty.</p>
</div>

<div class="card mb-6"><div class="card-header"><h2 class="card-title">Server requirements</h2><?= $allOk ? badge('active', 'Ready') : badge('failed', 'Action needed') ?></div>
  <ul class="divide-y divide-ink-100 text-sm dark:divide-ink-800">
    <?php foreach ($checks as [$label, $ok, $hint, $required]): ?>
      <li class="flex items-start gap-3 px-4 py-2.5">
        <?= $ok ? icon('circle-check', 'mt-0.5 h-4 w-4 shrink-0 text-emerald-600') : icon($required ? 'circle-x' : 'circle-alert', 'mt-0.5 h-4 w-4 shrink-0 ' . ($required ? 'text-red-600' : 'text-amber-500')) ?>
        <span class="flex-1"><?= e($label) ?><?php if ($hint && !$ok): ?><span class="block text-xs text-ink-500"><?= e($hint) ?></span><?php endif; ?></span>
      </li>
    <?php endforeach; ?>
  </ul>
  <?= field_error('requirements') ?>
</div>

<?php if ($allOk): ?>
<form method="post" action="<?= e(url('/install?step=install')) ?>" class="space-y-6" novalidate>
  <?= csrf_field() ?><input type="hidden" name="step" value="install">
  <fieldset class="space-y-4"><legend class="mb-2 text-sm font-semibold">Company</legend>
    <?= form_field('company_name', ['label' => 'Company name', 'required' => true, 'col' => 'full'], 'Carzenx Pvt. Ltd.') ?>
    <?= form_field('app_url', ['label' => 'Application URL', 'required' => true, 'help' => 'For example https://app.carzenx.in'], (App\Core\Request::isSecure() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '')) ?>
    <div class="grid grid-cols-2 gap-4">
      <?= form_field('timezone', ['label' => 'Timezone', 'type' => 'select', 'required' => true, 'options' => array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers())], 'Asia/Kolkata') ?>
      <?= form_field('currency', ['label' => 'Currency', 'type' => 'select', 'required' => true, 'options' => ['INR' => 'INR (₹)']], 'INR') ?>
    </div>
  </fieldset>
  <fieldset class="space-y-4"><legend class="mb-2 text-sm font-semibold">Database (from hPanel → Databases)</legend>
    <div class="grid grid-cols-3 gap-4"><div class="col-span-2"><?= form_field('db_host', ['label' => 'Host', 'required' => true], 'localhost') ?></div><?= form_field('db_port', ['label' => 'Port', 'required' => true], '3306') ?></div>
    <?= form_field('db_name', ['label' => 'Database name', 'required' => true, 'placeholder' => 'u123456789_carzenx']) ?>
    <?= form_field('db_user', ['label' => 'Database username', 'required' => true]) ?>
    <div><label class="label" for="db_password">Database password</label><input class="input" type="password" id="db_password" name="db_password" autocomplete="new-password"><?= field_error('db_password') ?></div>
  </fieldset>
  <fieldset class="space-y-4"><legend class="mb-2 text-sm font-semibold">Super Admin account</legend>
    <?= form_field('admin_name', ['label' => 'Full name', 'required' => true]) ?>
    <?= form_field('admin_email', ['label' => 'Email', 'type' => 'email', 'required' => true]) ?>
    <div><label class="label" for="admin_password">Password</label><input class="input" type="password" id="admin_password" name="admin_password" required autocomplete="new-password"><p class="help">At least 10 characters with upper- and lower-case letters and a number.</p><?= field_error('admin_password') ?></div>
    <div><label class="label" for="admin_password_confirmation">Confirm password</label><input class="input" type="password" id="admin_password_confirmation" name="admin_password_confirmation" required autocomplete="new-password"></div>
  </fieldset>
  <button class="btn-primary w-full" type="submit"><?= icon('rocket') ?>Install now</button>
  <p class="text-center text-xs text-ink-500">Creates tables, default roles and configuration, your Super Admin account, and secure application keys. No sample business data is inserted.</p>
</form>
<?php else: ?>
  <p class="text-sm text-red-600">Fix the failed requirements above and reload this page.</p>
<?php endif; ?>
