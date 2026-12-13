<?php
declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function render(string $template, array $vars = [], ?string $layout = 'layout'): string
    {
        $content = self::partial($template, $vars);
        if ($layout === null) {
            return $content;
        }
        return self::partial($layout, $vars + ['content' => $content]);
    }

    public static function partial(string $template, array $vars = []): string
    {
        $file = MMC_ROOT . '/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Vorlage fehlt: ' . $template);
        }
        extract($vars, EXTR_SKIP);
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
