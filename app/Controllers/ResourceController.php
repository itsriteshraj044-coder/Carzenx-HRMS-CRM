<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Resources\Resource;
use App\Services\Exporter;
use App\Services\Recent;

/** Generic CRUD controller driven by App\Resources definitions. */
final class ResourceController
{
    private function resource(string $slug, string $action): Resource
    {
        $r = Resource::find($slug);
        if (!$r) throw new HttpException(404);
        if (!$r->can($action)) throw new HttpException(403);
        return $r;
    }

    /** Builds filtered query parts shared by index + export. */
    private function query(Resource $r): array
    {
        [$select, $joins] = $r->listSelect();
        [$where, $params] = $r->baseWhere();
        $q = Request::str('q');
        if ($q !== '' && $r->searchable) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(' . implode(' OR ', array_map(fn($c) => (str_contains($c, '.') ? DB::ident($c) : 't.' . DB::ident($c)) . ' LIKE ?', $r->searchable)) . ')';
            foreach ($r->searchable as $_) $params[] = $like;
        }
        foreach ($r->filterFields() as $name => $f) {
            $type = $f['type'] ?? 'text';
            if (in_array($type, ['date', 'datetime'], true)) {
                $from = Request::str($name . '_from');
                $to = Request::str($name . '_to');
                if ($from !== '' && strtotime($from)) { $where[] = 't.' . DB::ident($name) . ' >= ?'; $params[] = date('Y-m-d', strtotime($from)); }
                if ($to !== '' && strtotime($to)) { $where[] = 't.' . DB::ident($name) . ' < ?'; $params[] = date('Y-m-d', strtotime($to . ' +1 day')); }
                continue;
            }
            $v = Request::str($name);
            if ($v === '') continue;
            $where[] = 't.' . DB::ident($name) . ' = ?';
            $params[] = $v;
        }
        $sort = $r->defaultSort;
        $sortable = array_keys($r->listFields());
        $s = Request::str('sort');
        if ($s !== '' && in_array(ltrim($s, '-'), $sortable, true)) {
            $sort = 't.' . DB::ident(ltrim($s, '-')) . (str_starts_with($s, '-') ? ' DESC' : ' ASC');
        }
        $sql = ' FROM ' . DB::ident($r->table) . ' t ' . implode(' ', $joins) . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        return [$select, $sql, $params, $sort];
    }

    public function index(string $slug): void
    {
        $r = $this->resource($slug, 'view');
        [$select, $sql, $params, $sort] = $this->query($r);
        $per = min(100, max(10, Request::int('per_page', 25)));
        $page = max(1, Request::int('page', 1));
        $total = (int) DB::value('SELECT COUNT(*)' . $sql, $params);
        $rows = DB::all('SELECT ' . implode(', ', $select) . $sql . ' ORDER BY ' . $sort . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $params);
        View::show('resource/index', ['r' => $r, 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'title' => $r->title]);
    }

    public function create(string $slug): void
    {
        $r = $this->resource($slug, 'create');
        $partial = Request::int('partial') === 1;
        $html = View::render('resource/form', ['r' => $r, 'row' => null, 'title' => 'New ' . $r->singular, 'partial' => $partial], $partial ? null : 'layouts/app');
        echo $html;
    }

    public function store(string $slug): void
    {
        $r = $this->resource($slug, 'create');
        $data = Validator::validate(Request::all(), $r->rules(), $r->labels());
        $r->assertRelations($data, null);
        $data = $r->beforeSave($data, null);
        $id = DB::transaction(function () use ($r, $data) {
            $cols = $r->toColumns($data);
            if ($r->numbering && empty($cols[$r->numbering['column']])) $cols[$r->numbering['column']] = Numbering::next($r->numbering['type']);
            if ($r->createdByColumn && $this->hasColumn($r->table, $r->createdByColumn)) $cols[$r->createdByColumn] = Auth::id();
            $id = DB::insert($r->table, $cols);
            $this->storeFiles($r, $id);
            $r->afterSave($id, $data, null);
            Audit::log('create', $r->slug, $id, null, $cols);
            return $id;
        });
        Response::success($r->singular . ' created.', '/' . $r->slug . '/' . $id);
    }

    public function show(string $slug, int $id): void
    {
        $r = $this->resource($slug, 'view');
        $row = $this->findRow($r, $id);
        Recent::touch($r->slug, $id, $r->singular . ': ' . $r->label($row), '/' . $r->slug . '/' . $id);
        $history = Auth::can('audit.view') ? DB::all('SELECT a.*, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.module = ? AND a.record_id = ? ORDER BY a.id DESC LIMIT 30', [$r->slug, $id]) : [];
        View::show('resource/show', ['r' => $r, 'row' => $row, 'history' => $history, 'title' => $r->label($row)]);
    }

    public function edit(string $slug, int $id): void
    {
        $r = $this->resource($slug, 'edit');
        $row = $this->findRow($r, $id);
        $partial = Request::int('partial') === 1;
        echo View::render('resource/form', ['r' => $r, 'row' => $row, 'title' => 'Edit ' . $r->singular, 'partial' => $partial], $partial ? null : 'layouts/app');
    }

    public function update(string $slug, int $id): void
    {
        $r = $this->resource($slug, 'edit');
        $row = $this->findRow($r, $id);
        $data = Validator::validate(Request::all() + ['id' => $id], $r->rules($row), $r->labels());
        $r->assertRelations($data, $row);
        $data = $r->beforeSave($data, $row);
        DB::transaction(function () use ($r, $data, $row, $id) {
            $cols = $r->toColumns($data);
            DB::update($r->table, $cols, 'id = ?', [$id]);
            $this->storeFiles($r, $id);
            $r->afterSave($id, $data, $row);
            Audit::log('update', $r->slug, $id, $row, $cols);
        });
        Response::success($r->singular . ' updated.', '/' . $r->slug . '/' . $id);
    }

    public function destroy(string $slug, int $id): void
    {
        $r = $this->resource($slug, 'delete');
        $row = $this->findRow($r, $id);
        if ($msg = $r->deleteBlocker($row)) throw new \App\Core\ValidationException(['_' => $msg], $msg);
        if ($r->softDelete) {
            DB::update($r->table, ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        } else {
            try {
                DB::query('DELETE FROM ' . DB::ident($r->table) . ' WHERE id = ?', [$id]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23000') throw new \App\Core\ValidationException(['_' => 'This record is in use and cannot be deleted. Deactivate it instead.'], 'This record is in use and cannot be deleted. Deactivate it instead.');
                throw $e;
            }
        }
        Audit::log('delete', $r->slug, $id, $row, null);
        Response::success($r->singular . ' deleted.', '/' . $r->slug);
    }

    public function export(string $slug): void
    {
        $r = $this->resource($slug, 'view');
        $exportPerm = $r->permMap['export'] ?? $r->perm . '.export';
        if (!Auth::can($exportPerm) && !Auth::can('reports.export')) throw new HttpException(403);
        [$select, $sql, $params, $sort] = $this->query($r);
        $cols = $r->listFields();
        $headers = array_map(fn($f) => $f['label'], $cols);
        $rows = [];
        foreach (DB::query('SELECT ' . implode(', ', $select) . $sql . ' ORDER BY ' . $sort . ' LIMIT 20000', $params) as $row) {
            $line = [];
            foreach (array_keys($cols) as $c) $line[] = $r->exportValue($c, $row);
            $rows[] = $line;
        }
        Audit::log('export', $r->slug, null, null, ['rows' => count($rows), 'format' => Request::str('format', 'csv')]);
        Exporter::send(Request::str('format', 'csv'), $r->title, array_values($headers), $rows);
    }

    private function findRow(Resource $r, int $id): array
    {
        [$select, $joins] = $r->listSelect();
        [$where, $params] = $r->baseWhere();
        $where[] = 't.id = ?';
        $params[] = $id;
        $row = DB::one('SELECT ' . implode(', ', $select) . ' FROM ' . DB::ident($r->table) . ' t ' . implode(' ', $joins) . ' WHERE ' . implode(' AND ', $where), $params);
        if (!$row) throw new HttpException(404);
        return $row;
    }

    private function storeFiles(Resource $r, int $id): void
    {
        foreach ($r->fields() as $name => $f) {
            if (($f['type'] ?? '') !== 'file') continue;
            $file = Request::file($name);
            if (!$file) continue;
            $fid = \App\Core\Files::store($file, $r->slug, $f['ext'] ?? \App\Core\Files::DOC_EXT);
            DB::update($r->table, [$f['column'] ?? $name => $fid], 'id = ?', [$id]);
        }
    }

    private function hasColumn(string $table, string $col): bool
    {
        static $cache = [];
        $k = $table . '.' . $col;
        return $cache[$k] ??= (bool) DB::value('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $col]);
    }
}
