<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= $e($title) ?></title>
<link rel="stylesheet" href="<?= $e(function_exists('asset') ? asset('css/app.css') : '/assets/css/app.css') ?>"></head>
<body class="grid min-h-screen place-items-center bg-grid p-6"><main class="card w-full max-w-md p-8 text-center">
<div class="mx-auto mb-4 grid h-14 w-14 place-items-center rounded-2xl bg-brand-50 text-xl font-bold text-brand-700"><?= (int) $status ?></div>
<h1 class="text-xl font-bold"><?= $e($title) ?></h1><p class="mt-2 text-sm text-ink-500"><?= $e($message) ?></p>
<?php if ($ref): ?><p class="mt-3 text-xs text-ink-400">Reference: <?= $e($ref) ?></p><?php endif; ?>
<div class="mt-6 flex justify-center gap-2"><a href="<?= $e(function_exists('url') ? url('/') : '/') ?>" class="btn-primary">Go to home</a></div>
</main></body></html>
