<?php
declare(strict_types=1);

namespace App\Resources;

use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Scope;

/**
 * Declarative definition of a CRUD module. The generic ResourceController renders
 * list / form / detail pages, validates input, applies permissions + data scope,
 * writes audit logs and exports from this definition.
 *
 * Field definition keys:
 *  label, type (text|email|mobile|phone|number|money|decimal|date|time|datetime|textarea|select|relation|bool|secret|file|color|year)
 *  rules (validator string, without required), required (bool), options ([v=>label]), relation ([table, labelSql, where?, params?])
 *  list (show in table), filter (filterable), form (default true), help, col ('full'|'half'), default, readonly_on_edit
 *  secret fields store <name>_enc + <name>_last4 columns.
 */
abstract class Resource
{
    public string $slug;
    public string $table;
    public string $title;
    public string $singular;
    public string $icon = 'database';
    public string $perm;
    /** Optional per-action permission override, e.g. ['view' => 'organization.view'] */
    public array $permMap = [];
    public ?array $scope = null;
    public bool $softDelete = true;
    public bool $hasTimestamps = true;
    public string $defaultSort = 't.id DESC';
    public array $searchable = [];
    public ?array $numbering = null; // ['column' => 'dsa_code', 'type' => 'dsa']
    public ?string $section = null;   // nav section for breadcrumbs
    public bool $creatable = true;
    public bool $editable = true;
    public bool $deletable = true;
    public ?string $createdByColumn = 'created_by';
    public string $labelColumn = 'name';
    public string $description = '';

    abstract public function fields(): array;

    public function permission(string $action): string
    {
        return $this->permMap[$action] ?? $this->perm . '.' . $action;
    }

    public function can(string $action): bool
    {
        if ($action === 'create' && !$this->creatable) return false;
        if ($action === 'edit' && !$this->editable) return false;
        if ($action === 'delete' && !$this->deletable) return false;
        return Auth::can($this->permission($action));
    }

    /** Fields shown in the form, resolved with defaults. */
    public function formFields(?array $row = null): array
    {
        $out = [];
        foreach ($this->fields() as $name => $f) {
            if (($f['form'] ?? true) === false) continue;
            $out[$name] = $f + ['type' => 'text', 'col' => 'half', 'required' => false];
        }
        return $out;
    }

    public function listFields(): array
    {
        return array_filter($this->fields(), fn($f) => !empty($f['list']));
    }

    public function filterFields(): array
    {
        return array_filter($this->fields(), fn($f) => !empty($f['filter']));
    }

    /** Extra SELECT columns + JOINs to show relation labels in lists. */
    public function listSelect(): array
    {
        $select = ['t.*'];
        $joins = [];
        $i = 0;
        foreach ($this->fields() as $name => $f) {
            if (($f['type'] ?? '') === 'relation' && (!empty($f['list']) || !empty($f['show']))) {
                $i++;
                [$table, $label] = $f['relation'];
                $alias = 'r' . $i;
                $joins[] = 'LEFT JOIN ' . DB::ident($table) . " {$alias} ON {$alias}.id = t." . DB::ident($name);
                $select[] = str_replace('{a}', $alias, $label) . ' AS ' . DB::ident($name . '__label');
            }
        }
        return [$select, $joins];
    }

    /** Base WHERE conditions (soft delete + scope + resource specific). */
    public function baseWhere(): array
    {
        $w = [];
        $p = [];
        if ($this->softDelete) $w[] = 't.deleted_at IS NULL';
        if ($this->scope !== null) {
            [$sw, $sp] = Scope::where('t', $this->scope);
            $w[] = $sw;
            array_push($p, ...$sp);
        }
        [$ew, $ep] = $this->extraWhere();
        if ($ew !== '') { $w[] = $ew; array_push($p, ...$ep); }
        return [$w, $p];
    }

    /** Additional WHERE fragment (alias t) for resources scoped through a parent table. */
    public function extraWhere(): array
    {
        return ['', []];
    }

    public function options(array $f, ?array $row = null, ?string $name = null): array
    {
        if (($f['type'] ?? '') === 'relation') {
            [$table, $label] = $f['relation'];
            $where = $f['relation'][2] ?? '1=1';
            $params = $f['relation'][3] ?? [];
            $labelSql = str_replace('{a}', 'x', $label);
            $soft = DB::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'deleted_at'", [$table]) ? ' AND x.deleted_at IS NULL' : '';
            [$sw, $sp] = self::relationScope($table);
            if ($sw !== '') {
                // Keep the record's current value selectable so editing other fields never clears it.
                $current = $row && $name !== null ? (int) ($row[$name] ?? 0) : 0;
                $where = '(' . $where . ') AND ((' . $sw . ')' . ($current ? ' OR x.id = ?' : '') . ')';
                $params = [...$params, ...$sp, ...($current ? [$current] : [])];
            }
            $rows = DB::pairs('SELECT x.id, ' . $labelSql . ' AS lbl FROM ' . DB::ident($table) . ' x WHERE ' . $where . $soft . ' ORDER BY lbl LIMIT 1000', $params);
            return $rows;
        }
        return $f['options'] ?? [];
    }

    /**
     * Record-level restriction (table alias x) for rows a user may link to in a relation field, so a form
     * can never attach a record (employee, customer, branch, user...) that lies outside the user's data scope.
     * Returns ['', []] when no restriction applies.
     */
    public static function relationScope(string $table): array
    {
        $u = Auth::user();
        if (!$u || ($u['data_scope'] === 'company' && $u['portal'] === 'staff')) return ['', []];
        switch ($table) {
            case 'employees': return Scope::where('x', \App\Controllers\EmployeeController::SCOPE);
            case 'customers': return Scope::where('x', \App\Controllers\CustomerController::SCOPE);
            case 'leads': return Scope::where('x', \App\Services\LeadService::SCOPE);
            case 'loan_applications': return Scope::where('x', \App\Services\LoanService::SCOPE);
            case 'vehicles':
                [$w, $p] = Scope::where('c', \App\Controllers\CustomerController::SCOPE);
                return ['(x.customer_id IS NULL OR x.customer_id IN (SELECT c.id FROM customers c WHERE ' . $w . '))', $p];
            case 'branches':
                $ids = Auth::branchIds() ?: [0];
                return ['x.id IN (' . DB::in($ids) . ')', $ids];
            case 'users':
                $ids = array_map('intval', array_keys(Scope::assignableUsers()));
                $ids[] = (int) $u['id'];
                return ['x.id IN (' . DB::in($ids) . ')', $ids];
        }
        return ['', []];
    }

    /**
     * Server-side check of every relation value: it must exist, match the field's own filter and lie inside
     * the user's scope. Unchanged values on edit are accepted as they are. Throws ValidationException.
     */
    public function assertRelations(array $data, ?array $existing): void
    {
        $errors = [];
        foreach ($this->formFields($existing) as $name => $f) {
            if ($f['type'] !== 'relation' || !array_key_exists($name, $data) || $data[$name] === null || $data[$name] === '') continue;
            $id = (int) $data[$name];
            if ($existing && (int) ($existing[$name] ?? 0) === $id) continue;
            [$table] = $f['relation'];
            $where = ['x.id = ?'];
            $params = [$id];
            if (!empty($f['relation'][2])) { $where[] = '(' . $f['relation'][2] . ')'; array_push($params, ...($f['relation'][3] ?? [])); }
            if (DB::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'deleted_at'", [$table])) $where[] = 'x.deleted_at IS NULL';
            [$sw, $sp] = self::relationScope($table);
            if ($sw !== '') { $where[] = '(' . $sw . ')'; array_push($params, ...$sp); }
            if (!DB::value('SELECT COUNT(*) FROM ' . DB::ident($table) . ' x WHERE ' . implode(' AND ', $where), $params)) {
                $errors[$name] = 'Select a valid ' . mb_strtolower($f['label'] ?? 'value') . '.';
            }
        }
        if ($errors) throw new \App\Core\ValidationException($errors, reset($errors));
    }

    /** Stops a (non-super) user from creating or changing pay-affecting records for their own employee profile. */
    protected static function blockSelf(array $data, ?array $existing, string $what): void
    {
        $me = Auth::employeeId();
        if (Auth::isSuper() || $me === null) return;
        if (in_array($me, [(int) ($data['employee_id'] ?? 0), (int) ($existing['employee_id'] ?? 0)], true)) {
            throw \App\Core\ValidationException::one('employee_id', "You cannot add or change {$what} for yourself. Ask another HR / payroll user.");
        }
    }

    /** Validation rules derived from field definitions. */
    public function rules(?array $existing = null): array
    {
        $rules = [];
        foreach ($this->formFields($existing) as $name => $f) {
            if ($existing && !empty($f['readonly_on_edit'])) continue;
            $r = [];
            $r[] = $f['required'] ? 'required' : 'nullable';
            $r[] = match ($f['type']) {
                'email' => 'email',
                'mobile' => 'mobile',
                'phone' => 'phone',
                'number' => 'numeric',
                'int' => 'int',
                'money' => 'money',
                'decimal' => 'decimal',
                'date' => 'date',
                'time' => 'time',
                'datetime' => 'datetime',
                'bool' => 'bool',
                'year' => 'year',
                'relation' => 'int',
                'select' => 'in:' . implode(',', array_map('strval', array_keys($f['options'] ?? []))),
                default => 'string',
            };
            if (!empty($f['rules'])) $r = [...$r, ...explode('|', str_replace('{id}', (string) ($existing['id'] ?? ''), $f['rules']))];
            if (!in_array($f['type'], ['textarea', 'number', 'int', 'money', 'decimal', 'bool', 'relation', 'select', 'date', 'datetime', 'time', 'year'], true)) {
                $r[] = 'len:' . ($f['max'] ?? 190);
            } elseif ($f['type'] === 'textarea') {
                $r[] = 'len:' . ($f['max'] ?? 5000);
            }
            $rules[$name] = implode('|', $r);
        }
        return $rules;
    }

    public function labels(): array
    {
        return array_map(fn($f) => $f['label'] ?? '', $this->fields());
    }

    /** Converts validated input to DB columns (handles secret / encrypted fields). */
    public function toColumns(array $data): array
    {
        $out = [];
        $fields = $this->fields();
        foreach ($data as $k => $v) {
            $f = $fields[$k] ?? [];
            if (($f['type'] ?? '') === 'secret') {
                if ($v === null || $v === '') continue; // blank = keep existing
                $out[$k . '_enc'] = Crypto::encrypt((string) $v);
                $out[$k . '_last4'] = substr((string) $v, -4);
                continue;
            }
            if (($f['type'] ?? '') === 'file') continue;
            $out[$k] = $v;
        }
        return $out;
    }

    public function beforeSave(array $data, ?array $existing): array { return $data; }
    public function afterSave(int $id, array $data, ?array $existing): void {}

    /** Return an error message to block deletion (e.g. record in use). */
    public function deleteBlocker(array $row): ?string { return null; }

    /** Related tabs on the detail page: [title, sql, params, columns[key=>label], link?] */
    public function tabs(array $row): array { return []; }

    /** Extra header actions on the detail page: [label, url, icon, method?, confirm?, perm?] */
    public function actions(array $row): array { return []; }

    public function label(array $row): string
    {
        return (string) ($row[$this->labelColumn] ?? ('#' . $row['id']));
    }

    /** Render a cell value for lists / detail page (HTML-safe). */
    public function display(string $name, array $row): string
    {
        $f = $this->fields()[$name] ?? ['type' => 'text'];
        $v = $row[$name] ?? null;
        return match ($f['type'] ?? 'text') {
            'relation' => e($row[$name . '__label'] ?? ($v ? '#' . $v : '—')),
            'select' => !empty($f['badge']) ? badge((string) $v, $f['options'][$v] ?? null) : e($f['options'][$v] ?? humanize((string) $v)),
            'bool' => $v ? badge('active', 'Yes') : '<span class="text-muted">No</span>',
            'money' => $v === null ? '—' : e(money($v)),
            'date' => e(fmt_date($v)),
            'datetime' => e(fmt_datetime($v)),
            'time' => e($v ? substr((string) $v, 0, 5) : '—'),
            'secret' => ($row[$name . '_last4'] ?? null) ? e('••••' . $row[$name . '_last4']) : '—',
            'mobile', 'phone' => $v ? '<a class="link" href="' . e(tel_link($v)) . '">' . e($v) . '</a>' : '—',
            'email' => $v ? '<a class="link" href="mailto:' . e($v) . '">' . e($v) . '</a>' : '—',
            'textarea' => $v ? nl2br(e($v)) : '—',
            'color' => $v ? '<span class="inline-flex items-center gap-2"><span class="h-3 w-3 rounded-full bg-' . e($v) . '-500"></span>' . e($v) . '</span>' : '—',
            default => ($v === null || $v === '') ? '—' : e($v),
        };
    }

    /** Plain-text value for exports. */
    public function exportValue(string $name, array $row): string
    {
        $f = $this->fields()[$name] ?? ['type' => 'text'];
        $v = $row[$name] ?? null;
        return match ($f['type'] ?? 'text') {
            'relation' => (string) ($row[$name . '__label'] ?? ''),
            'select' => (string) ($f['options'][$v] ?? $v ?? ''),
            'bool' => $v ? 'Yes' : 'No',
            'secret' => ($row[$name . '_last4'] ?? null) ? '****' . $row[$name . '_last4'] : '',
            default => (string) ($v ?? ''),
        };
    }

    public static function registry(): array
    {
        return require __DIR__ . '/registry.php';
    }

    public static function find(string $slug): ?self
    {
        $cls = self::registry()[$slug] ?? null;
        return $cls ? new $cls() : null;
    }

    // Shared option lists
    public static function states(): array
    {
        $s = ['Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala',
            'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura',
            'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Andaman and Nicobar Islands', 'Chandigarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi',
            'Jammu and Kashmir', 'Ladakh', 'Lakshadweep', 'Puducherry'];
        return array_combine($s, $s);
    }

    public static function employmentTypes(): array
    {
        return ['salaried' => 'Salaried', 'self_employed_business' => 'Self-employed (Business)', 'self_employed_professional' => 'Self-employed (Professional)', 'retired' => 'Retired / Pensioner', 'other' => 'Other'];
    }

    public static function branchRelation(): array
    {
        return ['branches', '{a}.name', 'x.is_active = 1'];
    }

    public static function userRelation(): array
    {
        return ['users', '{a}.name', "x.status = 'active'"];
    }

    public static function employeeRelation(): array
    {
        return ['employees', "CONCAT({a}.first_name, ' ', COALESCE({a}.last_name, ''), ' · ', {a}.employee_code)", "x.status NOT IN ('exited','terminated')"];
    }
}
