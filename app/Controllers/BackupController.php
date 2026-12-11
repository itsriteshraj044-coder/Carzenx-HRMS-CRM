<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\BackupService;

final class BackupController extends Controller
{
    public function index(): void
    {
        $rows = DB::all("SELECT b.*, u.name FROM backups b LEFT JOIN users u ON u.id = b.created_by WHERE b.status <> 'deleted' ORDER BY b.id DESC LIMIT 100");
        $body = data_table($rows, [
            'f' => ['Backup', fn($b) => '<span class="font-mono text-xs">' . e($b['file_name']) . '</span><div class="text-xs text-ink-500">' . e(humanize($b['type']) . ' · ' . $b['trigger_type'] . ($b['name'] ? ' · ' . $b['name'] : '')) . '</div>'],
            'w' => ['Created', fn($b) => e(fmt_datetime($b['created_at']))], 's' => ['Size', fn($b) => $b['size'] ? e(number_format($b['size'] / 1048576, 2) . ' MB') : '—'],
            'st' => ['Status', fn($b) => badge($b['status'] === 'completed' ? 'success' : ($b['status'] === 'failed' ? 'failed' : 'pending'), $b['status']) . ($b['notes'] ? '<div class="text-xs text-red-600">' . e($b['notes']) . '</div>' : '')],
            'x' => ['', fn($b) => $b['status'] === 'completed' ? '<div class="flex justify-end gap-1">' . btn_link('Download', '/backups/' . $b['id'] . '/download', 'download', 'btn-secondary btn-sm') . post_button('Delete', '/backups/' . $b['id'] . '/delete', 'btn-ghost btn-sm text-red-600', '', ['confirm' => 'Delete this backup file?', 'danger' => true]) . '</div>' : ''],
        ], null, 'bk', empty_state('No backups yet', 'Create a backup now or enable automatic backups in Settings → Backups.', 'database-backup'));
        $actions = post_button('Back up database', '/backups', 'btn-primary', 'database', ['fields' => ['type' => 'database'], 'confirm' => 'Create a full database backup now? This may take a minute.'])
            . post_button('Back up documents', '/backups', 'btn-secondary', 'folder-archive', ['fields' => ['type' => 'documents'], 'confirm' => 'Archive all private documents now?']);
        $this->list('Backups', $body, ['actions' => $actions, 'subtitle' => 'Stored outside the web root and downloadable only by authorised administrators. Keep an off-site copy.', 'crumbs' => ['Backups' => null],
            'after' => '<div class="card mt-5 p-5 text-sm"><h2 class="mb-2 font-semibold">Restoring</h2><ol class="list-decimal space-y-1 pl-5 text-ink-600 dark:text-ink-300"><li>Download the .sql.gz file and extract it.</li><li>In hPanel → Databases → phpMyAdmin, select the (empty) database and use Import.</li><li>For documents, extract the zip into <code>storage/private/</code> via File Manager.</li><li>Keep the same <code>APP_KEY</code> in .env — encrypted fields cannot be read without it.</li></ol><p class="mt-2 text-xs text-ink-500">See BACKUP_AND_RESTORE.md for the full procedure.</p></div>']);
    }

    public function create(): void
    {
        $type = Request::str('type');
        $id = match ($type) { 'database' => BackupService::database(), 'documents' => BackupService::documents(), default => throw ValidationException::one('type', 'Unknown backup type.') };
        Audit::log('create', 'backups', $id, null, ['type' => $type]);
        Response::success('Backup completed.', '/backups');
    }

    public function download(int $id): void
    {
        $b = DB::one("SELECT * FROM backups WHERE id = ? AND status = 'completed'", [$id]) ?? throw new HttpException(404);
        $path = BackupService::DIR . '/' . basename($b['file_name']);
        Audit::log('download', 'backups', $id, null, null, 'Backup downloaded');
        Response::download($path, $b['file_name'], $b['type'] === 'database' ? 'application/gzip' : 'application/zip');
    }

    public function destroy(int $id): void
    {
        $b = DB::find('backups', $id) ?? throw new HttpException(404);
        @unlink(BackupService::DIR . '/' . basename($b['file_name']));
        DB::update('backups', ['status' => 'deleted'], 'id = ?', [$id]);
        Audit::log('delete', 'backups', $id);
        Response::success('Backup deleted.', '/backups');
    }
}
