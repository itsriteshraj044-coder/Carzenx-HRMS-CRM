<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small router with named parameters ({id} matches digits, {slug} matches word chars)
 * and string middleware: auth, guest, perm:<key>[|<key>], portal:<staff|dsa|dealer>.
 * CSRF is verified automatically for every non-GET request except routes marked 'nocsrf'.
 */
final class Router
{
    private array $routes = [];
    private array $groupMw = [];
    private string $groupPrefix = '';

    public function get(string $path, callable|array $handler, array $mw = []): void { $this->add('GET', $path, $handler, $mw); }
    public function post(string $path, callable|array $handler, array $mw = []): void { $this->add('POST', $path, $handler, $mw); }

    public function group(string $prefix, array $mw, callable $fn): void
    {
        [$p, $m] = [$this->groupPrefix, $this->groupMw];
        $this->groupPrefix = $p . $prefix;
        $this->groupMw = [...$m, ...$mw];
        $fn($this);
        [$this->groupPrefix, $this->groupMw] = [$p, $m];
    }

    private function add(string $method, string $path, callable|array $handler, array $mw): void
    {
        $full = '/' . trim($this->groupPrefix . $path, '/');
        $regex = preg_replace_callback('/\{(\w+)\}/', static function ($m) {
            return $m[1] === 'id' || str_ends_with($m[1], '_id') ? '(?P<' . $m[1] . '>\d+)' : '(?P<' . $m[1] . '>[A-Za-z0-9_-]+)';
        }, $full);
        $this->routes[] = [$method, '#^' . $regex . '$#', $handler, [...$this->groupMw, ...$mw]];
    }

    public function has(string $method, string $path): bool
    {
        foreach ($this->routes as [$m, $re]) if ($m === $method && preg_match($re, $path)) return true;
        return false;
    }

    public function dispatch(string $method, string $path): void
    {
        $allowed = false;
        foreach ($this->routes as [$m, $re, $handler, $mw]) {
            if (!preg_match($re, $path, $match)) continue;
            $allowed = true;
            if ($m !== $method) continue;
            Request::$params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            try {
                $this->runMiddleware($mw, $method);
                $args = array_values(array_map(fn($v) => ctype_digit($v) ? (int) $v : $v, Request::$params));
                if (is_array($handler)) {
                    [$cls, $fn] = $handler;
                    (new $cls())->$fn(...$args);
                } else {
                    $handler(...$args);
                }
            } catch (ValidationException $e) {
                if (Request::wantsJson()) Response::json(['ok' => false, 'error' => $e->getMessage(), 'errors' => $e->errors], 422);
                Session::flash('error', $e->getMessage());
                Session::flash('errors', $e->errors);
                Session::flash('old', array_diff_key($_POST, array_flip(['password', 'password_confirmation', '_token', 'current_password'])));
                Response::back();
            }
            return;
        }
        throw new HttpException($allowed ? 405 : 404, $allowed ? 'Method not allowed.' : '');
    }

    private function runMiddleware(array $mw, string $method): void
    {
        if ($method !== 'GET' && !in_array('nocsrf', $mw, true)) Csrf::verify();
        foreach ($mw as $m) {
            [$name, $arg] = array_pad(explode(':', $m, 2), 2, null);
            switch ($name) {
                case 'auth':
                    Auth::requireLogin();
                    break;
                case 'guest':
                    if (Auth::check()) Response::redirect(Auth::homeUrl());
                    break;
                case 'perm':
                    $any = explode('|', (string) $arg);
                    $ok = false;
                    foreach ($any as $p) if (Auth::can($p)) { $ok = true; break; }
                    if (!$ok) throw new HttpException(403);
                    break;
                case 'portal':
                    if (Auth::portal() !== $arg) throw new HttpException(403);
                    break;
            }
        }
    }
}
