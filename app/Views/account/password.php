<?php $crumbs = ['Account & security' => '/account', 'Change password' => null]; echo page_header('Change password'); ?>
<?php if ($forced): ?><div class="mb-4 max-w-xl rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">Your administrator requires you to set a new password before continuing.</div><?php endif; ?>
<div class="card max-w-xl"><div class="card-body">
<form method="post" action="<?= e(url('/account/password')) ?>" data-ajax class="space-y-4">
  <?= csrf_field() ?>
  <div><label class="label" for="current_password">Current password</label><input class="input" type="password" id="current_password" name="current_password" required autocomplete="current-password"><?= field_error('current_password') ?></div>
  <div><label class="label" for="password">New password</label><input class="input" type="password" id="password" name="password" required autocomplete="new-password"><p class="help">At least 10 characters with upper- and lower-case letters and a number.</p><?= field_error('password') ?></div>
  <div><label class="label" for="password_confirmation">Confirm new password</label><input class="input" type="password" id="password_confirmation" name="password_confirmation" required autocomplete="new-password"><?= field_error('password_confirmation') ?></div>
  <div class="flex justify-end"><button class="btn-primary" type="submit">Update password</button></div>
</form>
</div></div>
