<?php
declare(strict_types=1);

namespace SpamDam\Web;

/** Base class for the page controllers: access checks and request helpers. */
abstract class Controller
{
    public function __construct(protected App $app)
    {
    }

    /**
     * The signed-in user's row; sends anyone else to the login page.
     * @return array<string,mixed>
     */
    protected function requireUser(): array
    {
        $user = $this->app->user();
        if ($user === null) {
            throw new RedirectException('/login');
        }
        return $user;
    }

    /**
     * Like requireUser(), but also needs users.is_admin; others get a 403.
     * @return array<string,mixed>
     */
    protected function requireAdmin(): array
    {
        $user = $this->requireUser();
        if (!(int) $user['is_admin']) {
            throw new HttpError(403, 'You need administrator rights for that.');
        }
        return $user;
    }

    /**
     * Renders templates/$template.php inside the page layout.
     * @param array<string,mixed> $vars
     */
    protected function render(string $template, array $vars = [], int $status = 200): Response
    {
        return new Response($this->app->page($template, $vars), $status);
    }

    /** Redirects, with an optional one-time message shown on the next page. */
    protected function redirect(string $to, ?string $flash = null): Response
    {
        if ($flash !== null) {
            $this->app->session->flash($flash);
        }
        return Response::redirect($to);
    }

    /**
     * A POST field as a trimmed string. Missing fields and arrays (name[]=...)
     * become '', so controllers never have to check the type.
     */
    protected function post(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    /** A query string parameter as a string ('' when missing or an array). Not trimmed. */
    protected function query(string $key): string
    {
        $v = $_GET[$key] ?? '';
        return is_string($v) ? $v : '';
    }
}
