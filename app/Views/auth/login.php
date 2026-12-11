<h1 class="text-2xl font-bold">Welcome back</h1>
<p class="mt-2 text-sm text-ink-500">Sign in to Carzenx Business Suite.</p>
<form method="post" action="<?= e(url('/login')) ?>" class="mt-8 space-y-4" novalidate>
  <?= csrf_field() ?>
  <div>
    <label class="label" for="email">Work email</label>
    <input class="input" type="email" id="email" name="email" value="<?= e(old('email')) ?>" required autocomplete="username" autofocus>
    <?= field_error('email') ?>
  </div>
  <div>
    <div class="flex items-center justify-between"><label class="label" for="password">Password</label><a href="<?= e(url('/forgot-password')) ?>" class="mb-1.5 text-xs font-semibold text-brand-700">Forgot password?</a></div>
    <input class="input" type="password" id="password" name="password" required autocomplete="current-password">
  </div>
  <button class="btn-primary h-11 w-full" type="submit">Sign in<?= icon('arrow-right') ?></button>
</form>
<p class="mt-8 flex items-center gap-2 text-xs text-ink-500"><?= icon('shield-check', 'h-4 w-4 text-emerald-600') ?>Protected session. Repeated failed attempts lock the account temporarily.</p>
