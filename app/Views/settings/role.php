<?php
$super = $role['slug'] === 'super_admin';
echo page_header($role['name'], ($role['is_system'] ? 'System role' : 'Custom role') . ' · ' . ucfirst($role['portal']) . ' portal', !$role['is_system'] ? post_button('Delete role', '/roles/' . $role['id'] . '/delete', 'btn-ghost text-red-600', 'trash-2', ['confirm' => 'Delete this role?', 'danger' => true]) : '');
?>
<?php if ($super): ?><div class="card p-6 text-sm">Super Admin has unrestricted access to every module and record. It cannot be edited.</div>
<?php else: ?>
<form method="post" action="<?= e(url('/roles/' . $role['id'])) ?>" data-ajax>
  <?= csrf_field() ?>
  <div class="card mb-5"><div class="card-body form-grid">
    <?= form_field('name', ['label' => 'Role name', 'required' => true], $role['name']) ?>
    <?= form_field('data_scope', ['label' => 'Data access (which records)', 'type' => 'select', 'required' => true, 'options' => $scopes, 'help' => 'Own = records they own; Team = their reporting line; Branch = assigned branches; Company = everything.'], $role['data_scope']) ?>
    <?= form_field('description', ['label' => 'Description', 'col' => 'full'], $role['description']) ?>
  </div></div>
  <?php if ($role['portal'] !== 'staff'): ?><div class="mb-5 rounded-xl border border-brand-100 bg-brand-50/60 p-4 text-sm dark:border-brand-500/20 dark:bg-brand-500/5">Partner portal roles are always restricted to the partner's own leads, applications, commissions and payouts. Staff permissions below have no effect for portal users.</div><?php endif; ?>
  <div class="mb-5 rounded-xl border border-ink-200 bg-ink-50 p-4 text-sm dark:border-ink-700 dark:bg-ink-800/50">Organization, Settings, Website Lead API, Audit Logs and Backups are reserved for Super Admin and cannot be given to any role.</div>
  <div class="card" data-bulk-scope><div class="card-header"><h2 class="card-title">Permissions</h2><label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" data-bulk-all>Select all</label></div>
    <div class="grid gap-px bg-ink-100 sm:grid-cols-2 xl:grid-cols-3 dark:bg-ink-800">
      <?php foreach ($modules as $m => $actions): ?>
        <fieldset class="bg-white p-4 dark:bg-ink-900"><legend class="mb-2 text-sm font-semibold"><?= e(humanize($m)) ?></legend>
          <?php foreach ($actions as $a => $label): $k = $m . '.' . $a; ?>
            <label class="flex items-center gap-2 py-0.5 text-sm"><input type="checkbox" class="checkbox" name="perms[]" value="<?= e($k) ?>" data-bulk-item<?= checked(isset($has[$k])) ?>><?= e($label) ?><?= in_array($a, ['sensitive', 'finance', 'approve', 'pay', 'lock', 'configure'], true) ? ' <span class="badge badge-amber">sensitive</span>' : '' ?></label>
          <?php endforeach; ?>
        </fieldset>
      <?php endforeach; ?>
    </div>
    <div class="flex justify-end border-t border-ink-100 p-4 dark:border-ink-800"><button class="btn-primary" type="submit" data-confirm="Save permission changes? This is recorded in the audit log.">Save role</button></div>
  </div>
</form>
<?php endif; ?>
