<h1 class="text-2xl font-bold">Reset your password</h1>
<p class="mt-2 text-sm text-ink-500">Enter your work email. If an account exists, we will email a secure reset link valid for 60 minutes.</p>
<form method="post" action="<?= e(url('/forgot-password')) ?>" class="mt-8 space-y-4">
  <?= csrf_field() ?>
  <div><label class="label" for="email">Work email</label><input class="input" type="email" id="email" name="email" required autofocus><?= field_error('email') ?></div>
  <button class="btn-primary h-11 w-full" type="submit">Send reset link</button>
  <a href="<?= e(url('/login')) ?>" class="btn-ghost w-full">Back to sign in</a>
</form>
