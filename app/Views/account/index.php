<?php $u = auth(); $crumbs = ['Account & security' => null];
echo page_header('Account & security', 'Manage your sign-in, sessions and preferences.', btn_link('Change password', '/account/password', 'key-round', 'btn-primary')); ?>
<div class="grid gap-5 lg:grid-cols-3">
  <div class="card lg:col-span-1"><div class="card-body flex items-center gap-4">
    <?= avatar($u['name'], 'h-14 w-14 text-base') ?>
    <div class="min-w-0"><div class="truncate text-lg font-semibold"><?= e($u['name']) ?></div><div class="truncate text-sm text-ink-500"><?= e($u['email']) ?></div>
      <div class="mt-1 flex flex-wrap gap-1"><?php foreach ($u['roles'] as $r) echo badge('info', $r['name']); ?></div></div>
  </div>
  <div class="divider"></div>
  <div class="card-body space-y-3 text-sm">
    <div class="flex justify-between"><span class="text-muted">Data access</span><span class="font-medium"><?= e(humanize($u['data_scope'])) ?></span></div>
    <div class="flex justify-between"><span class="text-muted">Last sign-in</span><span><?= e(fmt_datetime($u['last_login_at'])) ?></span></div>
    <div class="flex justify-between"><span class="text-muted">Password changed</span><span><?= e(fmt_date($u['password_changed_at'])) ?></span></div>
    <form method="post" action="<?= e(url('/account/otp')) ?>" class="flex items-center justify-between gap-3 border-t border-ink-100 pt-3 dark:border-ink-800">
      <?= csrf_field() ?><input type="hidden" name="enabled" value="<?= $u['email_otp_enabled'] ? 0 : 1 ?>">
      <span><span class="font-medium">Email OTP at sign-in</span><span class="block text-xs text-ink-500"><?= $u['email_otp_enabled'] ? 'Enabled' : 'Disabled' ?></span></span>
      <button class="btn-secondary btn-sm" type="submit"><?= $u['email_otp_enabled'] ? 'Disable' : 'Enable' ?></button>
    </form>
  </div></div>

  <div class="card lg:col-span-2"><div class="card-header"><h2 class="card-title">Active sessions</h2>
    <?= count($sessions) > 1 ? post_button('Sign out other sessions', '/account/sessions/revoke', 'btn-secondary btn-sm', 'log-out', ['confirm' => 'Sign out every other device?']) : '' ?></div>
    <?= data_table($sessions, [
        'ua' => ['Device', fn($s) => '<span class="block max-w-md truncate">' . e($s['user_agent']) . '</span>' . ($s['id'] === $currentSid ? badge('active', 'This device') : '')],
        'ip' => ['IP', fn($s) => e($s['ip'])],
        'last' => ['Last active', fn($s) => e(time_ago($s['last_activity']))],
    ]) ?>
  </div>

  <div class="card lg:col-span-3"><div class="card-header"><h2 class="card-title">Recent sign-in activity</h2></div>
    <?= data_table($logins, [
        'when' => ['When', fn($l) => e(fmt_datetime($l['created_at']))],
        'status' => ['Result', fn($l) => badge($l['status'] === 'success' ? 'success' : ($l['status'] === 'logout' ? 'info' : 'failed'), humanize($l['status']))],
        'ip' => ['IP', fn($l) => e($l['ip'])],
        'ua' => ['Device', fn($l) => '<span class="block max-w-sm truncate">' . e($l['user_agent']) . '</span>'],
    ]) ?>
  </div>
</div>
