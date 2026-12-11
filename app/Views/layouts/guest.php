<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(base_path_prefix()) ?>">
<meta name="robots" content="noindex, nofollow">
<title><?= e(($title ?? 'Sign in') . ' · Carzenx Business Suite') ?></title>
<link rel="icon" type="image/png" href="<?= e(asset('images/favicon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="min-h-screen bg-white dark:bg-ink-950">
<div class="grid min-h-screen lg:grid-cols-[1fr_minmax(0,560px)]">
  <section class="relative hidden overflow-hidden bg-ink-950 p-12 text-white lg:flex lg:flex-col lg:justify-between">
    <div class="absolute inset-0 opacity-60" style="background:radial-gradient(60% 50% at 20% 10%,rgba(18,72,255,.55),transparent 70%),radial-gradient(40% 40% at 90% 90%,rgba(255,24,37,.35),transparent 70%)"></div>
    <div class="absolute inset-0 bg-grid opacity-40"></div>
    <img src="<?= e(asset('images/carzenx-logo-light.png')) ?>" alt="Carzenx" class="relative h-10 w-auto self-start">
    <div class="relative max-w-lg">
      <p class="text-sm font-semibold uppercase tracking-[0.2em] text-brand-300">Carzenx Business Suite</p>
      <h1 class="mt-4 text-4xl font-bold leading-tight">People, pipeline and payouts — in one place.</h1>
      <p class="mt-4 text-ink-300">HRMS and car-finance CRM for Carzenx teams, DSA partners and dealers.</p>
      <div class="mt-10 grid grid-cols-3 gap-4 text-sm">
        <div class="rounded-xl border border-white/10 bg-white/5 p-4"><i data-lucide="users" class="mb-2 h-5 w-5 text-brand-300"></i>HRMS &amp; payroll</div>
        <div class="rounded-xl border border-white/10 bg-white/5 p-4"><i data-lucide="file-text" class="mb-2 h-5 w-5 text-brand-300"></i>Loan pipeline</div>
        <div class="rounded-xl border border-white/10 bg-white/5 p-4"><i data-lucide="wallet" class="mb-2 h-5 w-5 text-brand-300"></i>Commissions</div>
      </div>
    </div>
    <p class="relative text-xs text-ink-400">© <?= date('Y') ?> Carzenx Pvt. Ltd. Authorised users only. Activity is logged.</p>
  </section>
  <main class="flex items-center justify-center px-5 py-10 sm:px-10">
    <div class="w-full max-w-md">
      <img src="<?= e(asset('images/carzenx-logo.png')) ?>" alt="Carzenx" class="mb-8 h-9 w-auto lg:hidden">
      <?= App\Core\View::section('content') ?>
    </div>
  </main>
</div>
<div id="toasts" class="pointer-events-none fixed inset-x-3 bottom-6 z-[70] flex flex-col items-center gap-2 sm:inset-x-auto sm:right-6 sm:items-end" aria-live="polite">
  <?php foreach (['success', 'error', 'info'] as $k): if ($m = App\Core\Session::getFlash($k)): ?><div class="toast" data-flash="<?= e($k) ?>"><?= e($m) ?></div><?php endif; endforeach; ?>
</div>
<script src="<?= e(asset('vendor/lucide.min.js')) ?>" defer></script>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
</body>
</html>
