<h1 class="text-2xl font-bold">Check your email</h1>
<p class="mt-2 text-sm text-ink-500">We sent a 6-digit sign-in code to your email address. It expires in 10 minutes.</p>
<form method="post" action="<?= e(url('/login/otp')) ?>" class="mt-8 space-y-4">
  <?= csrf_field() ?>
  <div>
    <label class="label" for="code">Sign-in code</label>
    <input class="input text-center font-mono text-lg tracking-[0.5em]" id="code" name="code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required autofocus>
    <?= field_error('code') ?>
  </div>
  <button class="btn-primary h-11 w-full" type="submit">Verify and sign in</button>
  <a href="<?= e(url('/login')) ?>" class="btn-ghost w-full">Back to sign in</a>
</form>
