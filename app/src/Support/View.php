<?php
declare(strict_types=1);

namespace App\Support;

final class View
{
    public static function render(string $view, array $data = [], string $layout = 'layout'): string
    {
        $content = self::capture($view, $data);
        $data['content'] = $content;
        return self::capture($layout, $data);
    }

    public static function capture(string $view, array $data = []): string
    {
        $file = BASE_PATH . '/views/' . ltrim($view, '/') . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('View not found: ' . $view);
        }
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public static function partial(string $view, array $data = []): string
    {
        return self::capture('partials/' . ltrim($view, '/'), $data);
    }
}
