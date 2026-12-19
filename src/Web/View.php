<?php
declare(strict_types=1);

namespace SpamDam\Web;

final class View
{
    public function __construct(private string $dir)
    {
    }

    /** @param array<string,mixed> $vars */
    public function render(string $template, array $vars = [], ?string $layout = 'layout'): string
    {
        $content = $this->renderFile($template, $vars);
        if ($layout === null) {
            return $content;
        }
        return $this->renderFile($layout, $vars + ['content' => $content]);
    }

    /** @param array<string,mixed> $vars */
    private function renderFile(string $template, array $vars): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $template)) {
            throw new \InvalidArgumentException('Bad template name');
        }
        $file = $this->dir . '/' . $template . '.php';
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }
}
