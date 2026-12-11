<div class="mb-8">
  <span class="badge badge-blue mb-3">Installation · Step 1 of 2</span>
  <h1 class="text-2xl font-bold">Verify setup access</h1>
  <p class="mt-2 text-sm text-ink-500">To protect this installation, enter the one-time setup code.</p>
</div>
<div class="mb-5 rounded-xl border border-brand-100 bg-brand-50/60 p-4 text-sm text-ink-700 dark:border-brand-500/20 dark:bg-brand-500/5 dark:text-ink-200">
  <?php if ($secretSource === 'env'): ?>
    Use the <code class="font-semibold">SETUP_SECRET</code> value you set in the <code>.env</code> file.
  <?php else: ?>
    A code was generated in <code class="font-semibold">storage/setup.secret</code>. Open it with Hostinger File Manager or FTP and paste it below. It is deleted after installation.
  <?php endif; ?>
</div>
<form method="post" action="<?= e(url('/install?step=secret')) ?>" class="space-y-4">
  <?= csrf_field() ?>
  <input type="hidden" name="step" value="secret">
  <div>
    <label class="label" for="secret">Setup code</label>
    <input class="input font-mono tracking-widest" id="secret" name="secret" required autocomplete="off" autofocus>
    <?= field_error('secret') ?>
  </div>
  <button class="btn-primary w-full" type="submit">Continue<?= icon('arrow-right') ?></button>
</form>
