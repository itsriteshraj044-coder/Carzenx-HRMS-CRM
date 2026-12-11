<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\View;
use App\Services\AnnouncementService;

/** Announcement feed and company policy library for all staff. */
final class NewsController extends Controller
{
    public function index(): void
    {
        $items = AnnouncementService::visible(50);
        $body = '<ul class="divide-y divide-ink-100 dark:divide-ink-800">';
        foreach ($items as $a) {
            $body .= '<li><a class="block px-5 py-4 hover:bg-ink-50 dark:hover:bg-ink-800" href="' . e(url('/news/' . $a['id'])) . '"><div class="flex items-center gap-2">' . ($a['is_pinned'] ? icon('pin', 'h-4 w-4 text-accent-500') : '') . '<span class="font-semibold ' . ($a['is_read'] ? '' : 'text-brand-700 dark:text-brand-300') . '">' . e($a['title']) . '</span>' . ($a['is_read'] ? '' : badge('info', 'New')) . '</div>'
                . '<p class="mt-1 line-clamp-2 text-sm text-ink-600 dark:text-ink-300">' . e(str_limit($a['body'], 220)) . '</p><div class="mt-1 text-xs text-ink-500">' . e(fmt_datetime($a['publish_at'])) . '</div></a></li>';
        }
        $body .= '</ul>';
        if (!$items) $body = empty_state('No announcements', 'Company announcements will appear here.', 'megaphone');
        $this->list('Announcements', $body, ['actions' => can('announcements.manage') ? btn_link('Manage announcements', '/announcements', 'settings-2', 'btn-primary') : '', 'crumbs' => ['Announcements' => null]]);
    }

    public function show(int $id): void
    {
        $a = null;
        foreach (AnnouncementService::visible(500) as $x) if ((int) $x['id'] === $id) { $a = $x; break; }
        if (!$a) throw new HttpException(404);
        DB::query('INSERT IGNORE INTO announcement_reads (announcement_id, user_id, read_at) VALUES (?, ?, NOW())', [$id, Auth::id()]);
        $html = '<div class="card max-w-3xl"><div class="card-body"><div class="mb-4 text-xs text-ink-500">' . e(fmt_datetime($a['publish_at'])) . '</div><div class="whitespace-pre-line text-[0.95rem] leading-relaxed">' . e($a['body']) . '</div></div></div>';
        View::show('generic/list', ['title' => $a['title'], 'body' => '', 'before' => $html, 'crumbs' => ['Announcements' => '/news', 'View' => null]]);
    }

    public function policies(): void
    {
        $rows = DB::all('SELECT * FROM company_policies WHERE deleted_at IS NULL AND is_active = 1 ORDER BY category, title');
        $body = data_table($rows, [
            'title' => ['Policy', fn($p) => '<span class="font-semibold">' . e($p['title']) . '</span><div class="text-xs text-ink-500">' . e(str_limit($p['summary'], 120)) . '</div>'],
            'cat' => ['Category', fn($p) => e($p['category'] ?? '—')], 'ver' => ['Version', fn($p) => e($p['version'] ?? '—')], 'eff' => ['Effective', fn($p) => e(fmt_date($p['effective_date']))],
            'dl' => ['', fn($p) => $p['file_id'] ? '<a class="btn-secondary btn-sm" href="' . e(url('/policies/' . $p['id'] . '/download')) . '" target="_blank" rel="noopener">' . icon('file-text') . 'Open</a>' : ''],
        ], null, 'pol', empty_state('No policies published', '', 'book-open'));
        $this->list('Company policies', $body, ['actions' => can('policies.manage') ? btn_link('Manage policies', '/company-policies', 'settings-2', 'btn-primary') : '', 'crumbs' => ['Policies' => null]]);
    }

    public function policyFile(int $id): void
    {
        $fid = DB::value('SELECT file_id FROM company_policies WHERE id = ? AND deleted_at IS NULL AND is_active = 1', [$id]) ?? throw new HttpException(404);
        Files::serve((int) $fid);
    }
}
