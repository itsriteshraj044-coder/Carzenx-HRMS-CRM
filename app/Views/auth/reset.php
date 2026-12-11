<h1 class="text-2xl font-bold">Choose a new password</h1>
<p class="mt-2 text-sm text-ink-500">At least 10 characters, with upper- and lower-case letters and a number.</p>
<form method="post" action="<?= e(url('/reset-password/' . $token)) ?>" class="mt-8 space-y-4">
  <?= csrf_field() ?>
  <div><label class="label" for="password">New password</label><input class="input" type="password" id="password" name="password" required autocomplete="new-password"><?= field_error('password') ?></div>
  <div><label class="label" for="password_confirmation">Confirm password</label><input class="input" type="password" id="password_confirmation" name="password_confirmation" required autocomplete="new-password"><?= field_error('password_confirmation') ?></div>
  <button class="btn-primary h-11 w-full" type="submit">Update password</button>
</form>
