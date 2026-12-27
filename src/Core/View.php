<?php

declare(strict_types=1);

namespace App\Core;

require_once __DIR__ . '/functions.php';

/** PHP sablonok a views mappából. A sablon neve mindig a kódból való, soha nem a kérésből. */
final readonly class View
{
    public function __construct(private string $directory, private Assets $assets)
    {
    }

    /**
     * Teljes oldal: a sablon kimenete a közös keretben. A keret a sablon változóit is látja.
     *
     * @param array<string, mixed> $data a sablon változói
     */
    public function page(string $template, string $title, array $data = [], string $csrfToken = ''): string
    {
        return $this->render('layout', [
            'title' => $title,
            'csrfToken' => $csrfToken,
            'content' => $this->render($template, $data),
            'template' => $template,
            'asset' => $this->assets->url(...),
        ] + $data);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): string
    {
        // Statikus függvény: a sablon csak a kapott változókat látja.
        $include = static function (string $__file, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__file;
        };
        ob_start();
        try {
            $include("{$this->directory}/{$template}.php", $data);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
