<?php
declare(strict_types=1);

namespace App\Core;

/** Plain-PHP templates in app/Views with layouts and named sections. */
final class View
{
    private static array $sections = [];
    private static array $stack = [];
    public static array $shared = [];

    public static function render(string $view, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = self::partial($view, $data);
        if ($layout === null) return $content;
        self::$sections['content'] = $content;
        return self::partial($layout, $data);
    }

    public static function partial(string $view, array $data = []): string
    {
        $file = APP_PATH . '/Views/' . $view . '.php';
        if (!is_file($file)) throw new \RuntimeException("View not found: {$view}");
        extract(array_merge(self::$shared, $data), EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    public static function start(string $name): void
    {
        self::$stack[] = $name;
        ob_start();
    }

    public static function stop(): void
    {
        $name = array_pop(self::$stack);
        self::$sections[$name] = (self::$sections[$name] ?? '') . ob_get_clean();
    }

    public static function section(string $name, string $default = ''): string
    {
        return self::$sections[$name] ?? $default;
    }

    public static function show(string $view, array $data = [], ?string $layout = 'layouts/app'): never
    {
        Security::headers();
        echo self::render($view, $data, $layout);
        exit;
    }
}
