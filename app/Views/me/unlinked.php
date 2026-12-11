<?php
/* My Workspace for a login that has no employee profile (e.g. the Super Admin created by the installer). */
use App\Core\Auth;

echo page_header('My workspace', 'Attendance, leave, payslips and targets for your own employee profile');
$canLink = can('employees.create') && can('users.create');
$text = $canLink
    ? 'Your login (' . (string) Auth::user()['email'] . ') is an admin account without an employee profile. To use attendance, leave and payslips yourself: create your employee profile (or open it if it already exists), then use "Link an existing login" on that profile and pick this login. Your admin rights stay the same.'
    : 'Your login is not linked to an employee profile yet. Ask HR to open your employee profile and use "Link an existing login".';
$action = $canLink
    ? btn_link('Add my employee profile', '/employees/create', 'user-plus', 'btn-primary') . ' ' . btn_link('Open employees', '/employees', 'users')
    : '';
?>
<div class="card"><div class="card-body">
  <?= empty_state('No employee profile linked to this login', $text, 'id-card', $action) ?>
</div></div>
