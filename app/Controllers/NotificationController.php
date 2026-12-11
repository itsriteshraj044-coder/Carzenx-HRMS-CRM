<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

final class NotificationController extends Controller
{
    /** Polled by the browser (AJAX). Lightweight: one indexed COUNT, optional latest 15. */
    public function feed(): void
    {
        $uid = Auth::id();
        $count = (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$uid]);
        $items = [];
        if (Request::int('items') === 1) {
            foreach (DB::all('SELECT id, title, body, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 15', [$uid]) as $n) {
                $items[] = ['title' => $n['title'], 'body' => $n['body'], 'is_read' => (bool) $n['is_read'], 'ago' => time_ago($n['created_at']), 'url' => url('/notifications/' . $n['id'] . '/open')];
            }
        }
        Response::json(['ok' => true, 'count' => $count, 'items' => $items]);
    }

    public function open(int $id): void
    {
        $n = DB::one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$id, Auth::id()]) ?? throw new HttpException(404);
        if (!$n['is_read']) DB::query('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ?', [$id]);
        $link = (string) $n['link'];
        Response::redirect($link !== '' && str_starts_with($link, '/') && !str_starts_with($link, '//') ? $link : '/notifications');
    }

    public function readAll(): void
    {
        DB::query('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0', [Auth::id()]);
        Response::success('All notifications marked as read.', '/notifications');
    }

    public function index(): void
    {
        $only = Request::str('filter') === 'unread';
        [$rows, $total, $page, $per] = $this->paginate('SELECT *', 'FROM notifications WHERE user_id = ?' . ($only ? ' AND is_read = 0' : ''), [Auth::id()], 'id DESC', 30);
        $body = '<ul class="divide-y divide-ink-100 dark:divide-ink-800">';
        foreach ($rows as $n) {
            $body .= '<li><a href="' . e(url('/notifications/' . $n['id'] . '/open')) . '" class="flex gap-3 px-5 py-3.5 hover:bg-ink-50 dark:hover:bg-ink-800 ' . ($n['is_read'] ? '' : 'bg-brand-50/40 dark:bg-brand-500/5') . '"><span class="mt-2 h-2 w-2 shrink-0 rounded-full ' . ($n['is_read'] ? 'bg-transparent' : 'bg-brand-600') . '"></span>'
                . '<span class="min-w-0 flex-1"><span class="block text-sm font-medium">' . e($n['title']) . '</span><span class="block text-sm text-ink-500">' . e($n['body']) . '</span></span><span class="shrink-0 text-xs text-ink-400">' . e(time_ago($n['created_at'])) . '</span></a></li>';
        }
        $body .= '</ul>' . ($rows ? pagination($total, $page, $per) : empty_state('No notifications', 'You are all caught up.', 'bell-off'));
        $tabs = $this->tabLinks(['all' => ['All', '/notifications'], 'unread' => ['Unread', '/notifications?filter=unread']], $only ? 'unread' : 'all');
        $this->list('Notifications', $body, ['tabs' => $tabs, 'actions' => post_button('Mark all as read', '/notifications/read-all', 'btn-secondary', 'check-check') . btn_link('Preferences', '/account/notifications', 'settings-2'), 'crumbs' => ['Notifications' => null]]);
    }
}
