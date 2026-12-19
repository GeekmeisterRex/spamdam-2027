<?php
declare(strict_types=1);

namespace SpamDam\Web;

/** Renders the plain-PHP templates in templates/. */
final class View
{
    public function __construct(private string $dir)
    {
    }

    /**
     * Renders $template, then wraps it in $layout (which prints $content).
     * Pass $layout = null for the bare template, e.g. for email bodies.
     * @param array<string,mixed> $vars
     */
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
        // Template names come from code, but refuse dots anyway so a name can
        // never point outside templates/.
        if (!preg_match('#^[a-z0-9_/-]+$#', $template)) {
            throw new \InvalidArgumentException('Bad template name');
        }
        $file = $this->dir . '/' . $template . '.php';
        // Templates escape every value with $e(...) for safe HTML output.
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Each $vars key becomes a local variable in the template. EXTR_SKIP
        // stops a key from overwriting $e, $file or $this.
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } finally {
            // Always close the buffer, even when the template throws.
            $out = (string) ob_get_clean();
        }
        return $out;
    }
}
