<?php $crumbs = ['Account & security' => '/account', 'Notification preferences' => null]; echo page_header('Notification preferences', 'Choose how you are alerted.'); ?>
<div class="card max-w-2xl">
<form method="post" action="<?= e(url('/account/notifications')) ?>" data-ajax>
  <?= csrf_field() ?>
  <table class="table"><thead><tr><th>Event</th><th class="text-center">In-app</th><th class="text-center">Email</th></tr></thead><tbody>
  <?php foreach (App\Core\Notifier::TYPES as $k => $label): $p = $prefs[$k] ?? ['in_app' => 1, 'email' => 0]; ?>
    <tr><td><?= e($label) ?></td>
      <td class="text-center"><input type="checkbox" class="checkbox" name="in_app[<?= e($k) ?>]" value="1"<?= checked($p['in_app']) ?> aria-label="In-app: <?= e($label) ?>"></td>
      <td class="text-center"><input type="checkbox" class="checkbox" name="email[<?= e($k) ?>]" value="1"<?= checked($p['email']) ?><?= $mailOn ? '' : ' disabled' ?> aria-label="Email: <?= e($label) ?>"></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <div class="flex items-center justify-between gap-3 border-t border-ink-100 p-4 dark:border-ink-800">
    <span class="text-xs text-ink-500"><?= $mailOn ? 'Emails are sent by the scheduled job.' : 'Email delivery is unavailable until SMTP is configured in Settings.' ?></span>
    <button class="btn-primary" type="submit">Save preferences</button></div>
</form>
</div>
