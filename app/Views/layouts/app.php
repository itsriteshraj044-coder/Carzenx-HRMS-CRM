<?php
use App\Core\Auth;
use App\Core\Session;
use App\Core\View;
use App\Services\Nav;

$u = Auth::user();
$theme = $u['theme'] ?? 'light';
$isPartner = Auth::portal() !== 'staff';
$sections = $isPartner ? ['Partner Portal' => Nav::partner()] : Nav::sections();
$branches = $isPartner ? [] : App\Core\Scope::allowedBranches();
$branchFilter = (int) Session::get('branch_filter', 0);
$crumbs = $crumbs ?? [];
?><!doctype html>
<html lang="en" class="<?= $theme === 'dark' ? 'dark' : '' ?>" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(base_path_prefix()) ?>">
<meta name="poll-seconds" content="<?= (int) App\Core\Config::get('app.polling_seconds', 60) ?>">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1248ff">
<title><?= e(($title ?? 'Dashboard') . ' · ' . app_name()) ?></title>
<link rel="icon" type="image/png" href="<?= e(asset('images/favicon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="min-h-screen">
<a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[100] focus:rounded-lg focus:bg-white focus:px-3 focus:py-2">Skip to content</a>

<!-- Sidebar (desktop fixed, mobile drawer) -->
<div id="drawer-backdrop" class="overlay hidden lg:hidden" data-drawer-close></div>
<aside id="sidebar" class="fixed inset-y-0 left-0 z-50 flex w-[17rem] -translate-x-full flex-col border-r border-ink-100 bg-white transition-transform duration-300 lg:translate-x-0 dark:border-ink-800 dark:bg-ink-900" aria-label="Main navigation">
  <div class="flex h-16 shrink-0 items-center justify-between gap-2 px-5">
    <a href="<?= e(url(Auth::homeUrl())) ?>" class="flex items-center gap-2.5">
      <img src="<?= e(asset('images/carzenx-logo.png')) ?>" alt="Carzenx" class="h-7 w-auto dark:hidden">
      <img src="<?= e(asset('images/carzenx-logo-light.png')) ?>" alt="Carzenx" class="hidden h-7 w-auto dark:block">
    </a>
    <button class="btn-icon lg:hidden" data-drawer-close aria-label="Close menu"><?= icon('x', 'h-5 w-5') ?></button>
  </div>
  <div class="px-5 pb-2 text-[0.7rem] font-semibold uppercase tracking-[0.12em] text-ink-400">Business Suite</div>
  <nav id="sidebar-nav" class="scrollbar-thin flex-1 overflow-y-auto px-3 pb-6">
    <?php foreach ($sections as $section => $items): ?>
      <div class="nav-section"><?= e($section) ?></div>
      <?php foreach ($items as $it): ?>
        <a href="<?= e(url($it['url'])) ?>" class="nav-link <?= Nav::isActive($it['url']) ? 'active' : '' ?>">
          <?= icon($it['icon'], 'h-[1.1rem] w-[1.1rem] shrink-0 text-ink-400') ?><span class="truncate"><?= e($it['label']) ?></span>
        </a>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>
  <script src="<?= e(asset('js/nav-scroll.js')) ?>"></script>
  <div class="border-t border-ink-100 p-3 dark:border-ink-800">
    <a href="<?= e(url('/account')) ?>" class="flex items-center gap-3 rounded-lg p-2 hover:bg-ink-50 dark:hover:bg-ink-800">
      <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-gradient-to-br from-brand-500 to-brand-700 text-xs font-bold text-white"><?= e(initials($u['name'] ?? '')) ?></span>
      <span class="min-w-0"><span class="block truncate text-sm font-semibold"><?= e($u['name'] ?? '') ?></span><span class="block truncate text-xs text-ink-500"><?= e(implode(', ', array_column($u['roles'] ?? [], 'name'))) ?></span></span>
    </a>
  </div>
</aside>

<div class="lg:pl-[17rem]">
  <!-- Top bar -->
  <header class="sticky top-0 z-30 border-b border-ink-100 bg-white/85 backdrop-blur-md dark:border-ink-800 dark:bg-ink-900/85">
    <div class="flex h-16 items-center gap-2 px-3 sm:gap-3 sm:px-6">
      <button class="btn-icon lg:hidden" data-drawer-open aria-label="Open menu"><?= icon('menu', 'h-5 w-5') ?></button>
      <?php if (!$isPartner): ?>
      <div class="relative min-w-0 flex-1 sm:max-w-md" id="global-search">
        <label for="search-input" class="sr-only">Search</label>
        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-ink-400"><?= icon('search') ?></span>
        <input id="search-input" type="search" autocomplete="off" placeholder="Search leads, customers, employees…" class="input h-10 rounded-full border-ink-100 bg-ink-50 pl-9 pr-12 dark:border-ink-800 dark:bg-ink-950" data-search-url="<?= e(url('/search')) ?>">
        <kbd class="pointer-events-none absolute right-3 top-1/2 hidden -translate-y-1/2 rounded border border-ink-200 px-1.5 text-[0.65rem] text-ink-400 sm:block dark:border-ink-700">/</kbd>
        <div id="search-results" class="dropdown left-0 right-auto hidden w-[min(92vw,32rem)] max-h-[70vh] overflow-y-auto" role="listbox"></div>
      </div>
      <?php else: ?><div class="flex-1"></div><?php endif; ?>

      <div class="ml-auto flex items-center gap-1 sm:gap-2">
        <?php if ($branches && count($branches) > 1): ?>
        <form method="post" action="<?= e(url('/account/branch-filter')) ?>" class="hidden md:block">
          <?= csrf_field() ?>
          <label class="sr-only" for="branch-filter">Branch</label>
          <select id="branch-filter" name="branch_id" class="input h-10 w-44 rounded-full py-0 text-xs" data-autosubmit>
            <option value="0">All my branches</option>
            <?= options($branches, $branchFilter) ?>
          </select>
        </form>
        <?php endif; ?>

        <?php if (!$isPartner && ($qc = Nav::quickCreate())): ?>
        <div class="relative" data-dropdown>
          <button class="btn-primary h-10 rounded-full px-3 sm:px-4" data-dropdown-toggle aria-haspopup="true" aria-expanded="false"><?= icon('plus') ?><span class="hidden sm:inline">Create</span></button>
          <div class="dropdown hidden" data-dropdown-menu>
            <?php foreach ($qc as [$l, $href, $ic]): ?>
              <a class="dropdown-item" href="<?= e(url($href)) ?>"><?= icon($ic, 'h-4 w-4 text-ink-400') ?><?= e($l) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <button class="btn-icon" data-theme-toggle aria-label="Toggle dark mode" data-url="<?= e(url('/account/theme')) ?>"><?= icon('moon', 'h-5 w-5 dark:hidden') ?><?= icon('sun', 'hidden h-5 w-5 dark:block') ?></button>

        <div class="relative" data-dropdown id="notif-root" data-url="<?= e(url('/notifications/feed')) ?>">
          <button class="btn-icon relative" data-dropdown-toggle aria-label="Notifications">
            <?= icon('bell', 'h-5 w-5') ?>
            <span id="notif-count" class="absolute right-1.5 top-1.5 hidden min-w-[1.1rem] rounded-full bg-accent-500 px-1 text-center text-[0.62rem] font-bold leading-[1.1rem] text-white"></span>
          </button>
          <div class="dropdown hidden w-[min(92vw,24rem)] p-0" data-dropdown-menu>
            <div class="flex items-center justify-between border-b border-ink-100 px-4 py-3 dark:border-ink-800">
              <span class="text-sm font-semibold">Notifications</span>
              <form method="post" action="<?= e(url('/notifications/read-all')) ?>" data-ajax><?= csrf_field() ?><button class="text-xs font-semibold text-brand-700">Mark all read</button></form>
            </div>
            <div id="notif-list" class="max-h-[60vh] overflow-y-auto"><div class="space-y-2 p-4"><div class="skeleton h-4 w-3/4"></div><div class="skeleton h-4 w-1/2"></div></div></div>
            <a href="<?= e(url('/notifications')) ?>" class="block border-t border-ink-100 px-4 py-2.5 text-center text-xs font-semibold text-brand-700 dark:border-ink-800">View all</a>
          </div>
        </div>

        <div class="relative" data-dropdown>
          <button class="flex items-center gap-2 rounded-full p-1 hover:bg-ink-100 dark:hover:bg-ink-800" data-dropdown-toggle aria-label="Account menu">
            <span class="grid h-8 w-8 place-items-center rounded-full bg-gradient-to-br from-brand-500 to-brand-700 text-xs font-bold text-white"><?= e(initials($u['name'] ?? '')) ?></span>
          </button>
          <div class="dropdown hidden" data-dropdown-menu>
            <div class="px-3 py-2"><div class="truncate text-sm font-semibold"><?= e($u['name'] ?? '') ?></div><div class="truncate text-xs text-ink-500"><?= e($u['email'] ?? '') ?></div></div>
            <div class="divider my-1"></div>
            <a class="dropdown-item" href="<?= e(url('/account')) ?>"><?= icon('user-cog', 'h-4 w-4 text-ink-400') ?>Account & security</a>
            <?php if (Auth::employeeId()): ?><a class="dropdown-item" href="<?= e(url('/me')) ?>"><?= icon('id-card', 'h-4 w-4 text-ink-400') ?>My workspace</a><?php endif; ?>
            <a class="dropdown-item" href="<?= e(url('/account/notifications')) ?>"><?= icon('bell-ring', 'h-4 w-4 text-ink-400') ?>Notification preferences</a>
            <div class="divider my-1"></div>
            <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button class="dropdown-item text-red-600"><?= icon('log-out', 'h-4 w-4') ?>Sign out</button></form>
          </div>
        </div>
      </div>
    </div>
  </header>

  <main id="main" class="mx-auto w-full max-w-[1600px] px-3 pb-28 pt-5 sm:px-6 lg:pb-10">
    <?php if ($crumbs): ?>
    <nav aria-label="Breadcrumb" class="mb-2 flex flex-wrap items-center gap-1 text-xs text-ink-500">
      <a href="<?= e(url(Auth::homeUrl())) ?>" class="hover:text-ink-800"><?= icon('house', 'h-3.5 w-3.5') ?></a>
      <?php foreach ($crumbs as $label => $href): ?>
        <?= icon('chevron-right', 'h-3 w-3') ?>
        <?php if ($href): ?><a class="hover:text-ink-800" href="<?= e(url($href)) ?>"><?= e($label) ?></a><?php else: ?><span class="text-ink-700 dark:text-ink-300"><?= e($label) ?></span><?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?= View::section('content') ?>
  </main>
</div>

<!-- Mobile bottom navigation -->
<nav class="mobile-nav safe-bottom fixed inset-x-0 bottom-0 z-40 border-t border-ink-100 bg-white/95 backdrop-blur lg:hidden dark:border-ink-800 dark:bg-ink-900/95" aria-label="Quick navigation">
  <div class="mx-auto grid max-w-lg grid-cols-5">
    <?php foreach (Nav::mobile() as $it): $act = Nav::isActive($it['url']); ?>
      <a href="<?= e(url($it['url'])) ?>" class="flex flex-col items-center gap-0.5 py-2 text-[0.68rem] font-medium <?= $act ? 'text-brand-700' : 'text-ink-500' ?>">
        <?= icon($it['icon'], 'h-5 w-5') ?><span class="truncate"><?= e($it['label']) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</nav>

<!-- Toasts -->
<div id="toasts" class="pointer-events-none fixed inset-x-3 bottom-20 z-[70] flex flex-col items-center gap-2 sm:inset-x-auto sm:bottom-6 sm:right-6 sm:items-end" aria-live="polite">
  <?php foreach (['success', 'error', 'info'] as $k): if ($m = Session::getFlash($k)): ?>
    <div class="toast" data-flash="<?= e($k) ?>"><?= e($m) ?></div>
  <?php endif; endforeach; ?>
</div>

<!-- Confirm dialog -->
<div id="confirm-modal" class="fixed inset-0 z-[80] hidden items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="confirm-title">
  <div class="overlay" data-confirm-cancel></div>
  <div class="modal-panel z-[81] p-6">
    <div class="flex gap-4">
      <div class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-amber-50 text-amber-600 dark:bg-amber-500/10"><?= icon('triangle-alert', 'h-5 w-5') ?></div>
      <div class="min-w-0 flex-1">
        <h3 id="confirm-title" class="text-base font-semibold">Are you sure?</h3>
        <p id="confirm-text" class="mt-1 text-sm text-ink-600 dark:text-ink-300"></p>
        <div id="confirm-input-wrap" class="mt-3 hidden"><label class="label" for="confirm-input" id="confirm-input-label">Reason</label><textarea id="confirm-input" class="input" rows="3"></textarea></div>
      </div>
    </div>
    <div class="mt-6 flex justify-end gap-2">
      <button class="btn-secondary" data-confirm-cancel>Cancel</button>
      <button class="btn-primary" id="confirm-ok">Confirm</button>
    </div>
  </div>
</div>

<!-- Slide-over -->
<div id="slideover" class="hidden" aria-hidden="true">
  <div class="overlay" data-slideover-close></div>
  <div class="slideover-panel translate-x-full" role="dialog" aria-modal="true">
    <div class="flex h-14 items-center justify-between border-b border-ink-100 px-5 dark:border-ink-800">
      <h2 id="slideover-title" class="text-base font-semibold"></h2>
      <button class="btn-icon" data-slideover-close aria-label="Close"><?= icon('x', 'h-5 w-5') ?></button>
    </div>
    <div id="slideover-body" class="flex-1 overflow-y-auto p-5"></div>
  </div>
</div>

<script src="<?= e(asset('vendor/lucide.min.js')) ?>" defer></script>
<script src="<?= e(asset('vendor/chart.umd.min.js')) ?>" defer></script>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
</body>
</html>
