<?php
declare(strict_types=1);

namespace SpamDam\Web;

abstract class Controller
{
    public function __construct(protected App $app)
    {
    }

    /** @return array<string,mixed> */
    protected function requireUser(): array
    {
        $user = $this->app->user();
        if ($user === null) {
            throw new RedirectException('/login');
        }
        return $user;
    }

    /** @return array<string,mixed> */
    protected function requireAdmin(): array
    {
        $user = $this->requireUser();
        if (!(int) $user['is_admin']) {
            throw new HttpError(403, 'You need administrator rights for that.');
        }
        return $user;
    }

    /** @param array<string,mixed> $vars */
    protected function render(string $template, array $vars = [], int $status = 200): Response
    {
        return new Response($this->app->page($template, $vars), $status);
    }

    protected function redirect(string $to, ?string $flash = null): Response
    {
        if ($flash !== null) {
            $this->app->session->flash($flash);
        }
        return Response::redirect($to);
    }

    protected function post(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    protected function query(string $key): string
    {
        $v = $_GET[$key] ?? '';
        return is_string($v) ? $v : '';
    }
}
