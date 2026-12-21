<?php
declare(strict_types=1);

/*
 * Emergency password reset, for when nobody can sign in (e.g. every Super Admin forgot the password).
 * Runs ONLY from the server's command line (SSH terminal); the web cannot reach it (cron/.htaccess denies all).
 *
 *   php cron/reset-password.php                      list Super Admin accounts
 *   php cron/reset-password.php <email>              type a new password (hidden, asked twice)
 *   php cron/reset-password.php <email> --generate   set a random temporary password, shown once;
 *                                                    the user must change it after signing in
 *
 * Also unlocks the account (failed attempts / lock), signs out its existing sessions and writes an audit entry.
 * The password is never accepted as a command-line argument, so it does not end up in the shell history.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function fail(string $s): never { fwrite(STDERR, "ERROR: $s\n"); exit(1); }

function askHidden(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $tty = DIRECTORY_SEPARATOR === '/' && function_exists('posix_isatty') ? @posix_isatty(STDIN) : stream_isatty(STDIN);
    if ($tty && DIRECTORY_SEPARATOR === '/') shell_exec('stty -echo');
    $line = fgets(STDIN);
    if ($tty && DIRECTORY_SEPARATOR === '/') { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
    if ($line === false) fail('No input. Run this in an interactive SSH terminal, or use --generate.');
    return rtrim($line, "\r\n");
}

function tempPassword(): string
{
    // Guaranteed upper, lower and digit; no look-alike characters.
    $up = 'ABCDEFGHJKLMNPQRSTUVWXYZ'; $lo = 'abcdefghijkmnpqrstuvwxyz'; $dg = '23456789'; $all = $up . $lo . $dg;
    $p = $up[random_int(0, strlen($up) - 1)] . $lo[random_int(0, strlen($lo) - 1)] . $dg[random_int(0, strlen($dg) - 1)];
    for ($i = 0; $i < 11; $i++) $p .= $all[random_int(0, strlen($all) - 1)];
    return str_shuffle($p);
}

if (!Config::get('app.installed')) fail('The application is not installed yet.');

$args = array_slice($argv, 1);
$generate = in_array('--generate', $args, true);
$email = trim((string) (array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')))[0] ?? ''));

if ($email === '') {
    $rows = DB::all("SELECT u.id, u.name, u.email, u.status, u.failed_attempts, u.locked_until, u.last_login_at
        FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
        WHERE r.slug = 'super_admin' AND u.deleted_at IS NULL ORDER BY u.id");
    out('Super Admin accounts:');
    if (!$rows) out('  (none found)');
    foreach ($rows as $r) {
        $locked = $r['locked_until'] && strtotime((string) $r['locked_until']) > time() ? ', LOCKED' : '';
        out(sprintf('  #%d  %-35s %s  [%s%s]  last login: %s', $r['id'], $r['email'], $r['name'], $r['status'], $locked, $r['last_login_at'] ?? 'never'));
    }
    out('');
    out('Reset one:  php cron/reset-password.php <email>            (type a new password)');
    out('       or:  php cron/reset-password.php <email> --generate (random temporary password)');
    exit(0);
}

$u = DB::one('SELECT id, name, email, status FROM users WHERE email = ? AND deleted_at IS NULL', [$email]);
if (!$u) fail("No user with email '$email'. Run without arguments to list Super Admins.");

if ($generate) {
    $pw = tempPassword();
} else {
    $pw = askHidden("New password for {$u['email']}: ");
    if ($err = Auth::validatePasswordStrength($pw)) fail($err);
    if ($pw !== askHidden('Repeat the new password: ')) fail('Passwords do not match. Nothing was changed.');
}

DB::transaction(function () use ($u, $pw, $generate) {
    DB::update('users', [
        'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
        'must_change_password' => $generate ? 1 : 0,
        'failed_attempts' => 0,
        'locked_until' => null,
        'password_changed_at' => date('Y-m-d H:i:s'),
    ], 'id = ?', [$u['id']]);
    DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$u['id']]);
});
Audit::log('password_reset_cli', 'users', (int) $u['id'], null, null, 'Password reset from the server command line');

out("Password reset for {$u['name']} <{$u['email']}>. Account unlocked, old sessions signed out.");
if ($generate) out("Temporary password (shown once): $pw\nThe user must choose a new password after signing in.");
if ($u['status'] !== 'active') out("NOTE: this account's status is '{$u['status']}', so it still cannot sign in until an admin activates it.");
exit(0);
