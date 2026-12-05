<?php
/**
 * View: renders PHP templates from app/Views inside a layout.
 *
 *   echo View::render('home', ['title' => 'Home']);        // uses app/Views/home.php inside layout.php
 *   echo View::partial('product-card', ['product' => $p]);  // fragment, no layout
 *
 * Inside a template, use e($text) for any text that comes from the database.
 */

declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function render(string $view, array $data = [], ?string $layout = 'layout'): string
    {
        $content = self::capture($view, $data);
        if ($layout === null) {
            return $content;
        }
        return self::capture($layout, $data + ['content' => $content]);
    }

    public static function partial(string $view, array $data = []): string
    {
        return self::capture($view, $data);
    }

    private static function capture(string $view, array $data): string
    {
        if (!preg_match('#^[A-Za-z0-9_/\-]+$#', $view)) {
            throw new \InvalidArgumentException('Invalid view name: ' . $view);
        }
        $file = VIEW_PATH . '/' . $view . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('View not found: ' . $view);
        }

        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
