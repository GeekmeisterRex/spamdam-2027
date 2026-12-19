<?php
declare(strict_types=1);

namespace SpamDam\Web;

use PDO;
use SpamDam\Config;
use SpamDam\Database;
use SpamDam\Mail\Composer;
use SpamDam\Mail\Sendmail;
use SpamDam\Repo\AddressRepo;
use SpamDam\Repo\DeliveryRepo;
use SpamDam\Repo\FlareRepo;
use SpamDam\Repo\UserRepo;

/**
 * Front controller: creates the shared services once per request, matches the
 * URL to a controller method, and turns errors into error pages. Controllers
 * reach the services through the public properties below.
 */
final class App
{
    public readonly PDO $db;
    public readonly UserRepo $users;
    public readonly AddressRepo $addresses;
    public readonly DeliveryRepo $deliveries;
    public readonly FlareRepo $flares;
    public readonly Auth $auth;
    public readonly Session $session;
    public readonly View $view;
    public readonly Sendmail $sendmail;

    /**
     * The signed-in user's row, loaded on first use by user() and then cached.
     * @var array<string,mixed>|null
     */
    private ?array $currentUser = null;
    private bool $userLoaded = false;

    /** @param PDO|null $db an existing connection (the tests pass one); null connects from the config */
    public function __construct(public readonly Config $config, ?PDO $db = null)
    {
        $this->db = $db ?? Database::connect($config);
        $this->users = new UserRepo($this->db);
        $this->addresses = new AddressRepo($this->db);
        $this->deliveries = new DeliveryRepo($this->db);
        $this->flares = new FlareRepo($this->db);
        $this->auth = new Auth(
            $this->db,
            $this->users,
            (int) $config->get('security.login_max_attempts', 5),
            (int) $config->get('security.login_window_minutes', 15)
        );
        $this->session = new Session(
            (bool) $config->get('security.cookie_secure', true),
            (int) $config->get('security.session_idle_minutes', 60)
        );
        $this->view = new View(dirname(__DIR__, 2) . '/templates');
        $this->sendmail = new Sendmail((string) $config->get('mail.sendmail_path', '/usr/sbin/sendmail'));
    }

    /** Handles the current request from the PHP superglobals and sends the response. */
    public function run(): void
    {
        $this->session->start();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        try {
            $response = $this->dispatch($method, $path);
        } catch (HttpError $e) {
            $response = new Response($this->page('error', ['title' => 'Error', 'message' => $e->getMessage()]), $e->status);
        } catch (\Throwable $e) {
            // Unexpected failure: log the details for the admin, show the user a generic page.
            error_log('spamdam: ' . $e);
            $response = new Response($this->page('error', ['title' => 'Error', 'message' => 'Something went wrong.']), 500);
        }
        // += keeps any header the controller already set. no-store keeps pages
        // with personal data out of browser and proxy caches.
        $response->headers += [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];
        $response->send();
    }

    /**
     * Finds the route for $method and $path and calls its handler. Numbers
     * captured by the pattern (\d+) are passed to the handler as int arguments.
     */
    public function dispatch(string $method, string $path): Response
    {
        $auth = new AuthController($this);
        $addr = new AddressController($this);
        $admin = new AdminController($this);
        $flare = new FlareController($this);

        // [HTTP method, path pattern, handler]. Every state-changing action is a
        // POST, so the CSRF check below covers all of them.
        $routes = [
            ['GET',  '#^/$#',                         [$addr, 'index']],
            ['GET',  '#^/login$#',                    [$auth, 'loginForm']],
            ['POST', '#^/login$#',                    [$auth, 'login']],
            ['POST', '#^/logout$#',                   [$auth, 'logout']],
            ['GET',  '#^/forgot$#',                   [$auth, 'forgotForm']],
            ['POST', '#^/forgot$#',                   [$auth, 'forgot']],
            ['GET',  '#^/reset$#',                    [$auth, 'resetForm']],
            ['POST', '#^/reset$#',                    [$auth, 'reset']],
            ['GET',  '#^/account$#',                  [$auth, 'accountForm']],
            ['POST', '#^/account$#',                  [$auth, 'account']],
            ['GET',  '#^/account/confirm-email$#',    [$auth, 'confirmEmailForm']],
            ['POST', '#^/account/confirm-email$#',    [$auth, 'confirmEmail']],
            ['GET',  '#^/addresses/new$#',            [$addr, 'newForm']],
            ['POST', '#^/addresses$#',                [$addr, 'create']],
            ['GET',  '#^/addresses/(\d+)/edit$#',     [$addr, 'editForm']],
            ['POST', '#^/addresses/(\d+)$#',          [$addr, 'update']],
            ['POST', '#^/addresses/(\d+)/delete$#',   [$addr, 'delete']],
            ['GET',  '#^/log$#',                      [$addr, 'log']],
            ['GET',  '#^/log/(\d+)$#',                [$addr, 'logEntry']],
            ['GET',  '#^/admin/users$#',              [$admin, 'users']],
            ['GET',  '#^/admin/users/new$#',          [$admin, 'newForm']],
            ['POST', '#^/admin/users$#',              [$admin, 'create']],
            ['GET',  '#^/admin/users/(\d+)/edit$#',   [$admin, 'editForm']],
            ['POST', '#^/admin/users/(\d+)$#',        [$admin, 'update']],
            ['POST', '#^/admin/users/(\d+)/delete$#', [$admin, 'delete']],
            ['GET',  '#^/admin/log$#',                [$admin, 'log']],
            ['GET',  '#^/flare$#',                    [$flare, 'form']],
            ['POST', '#^/flare$#',                    [$flare, 'send']],
        ];

        // Remembers whether the path exists for another method, to answer 405
        // instead of 404.
        $pathMatched = false;
        foreach ($routes as [$m, $re, $handler]) {
            if (!preg_match($re, $path, $args)) {
                continue;
            }
            $pathMatched = true;
            if ($m !== $method) {
                continue;
            }
            if ($method === 'POST' && !$this->session->checkCsrf($_POST['csrf'] ?? null)) {
                throw new HttpError(400, 'Your session expired. Go back, reload the page and try again.');
            }
            array_shift($args); // drop the full match, keep the captured ids
            try {
                return $handler(...array_map('intval', $args));
            } catch (RedirectException $r) {
                return Response::redirect($r->location);
            }
        }
        throw new HttpError($pathMatched ? 405 : 404, $pathMatched ? 'Method not allowed.' : 'Page not found.');
    }

    /**
     * The signed-in user, or null. A session whose session_version no longer
     * matches the users row (password changed or reset) is logged out here.
     * @return array<string,mixed>|null
     */
    public function user(): ?array
    {
        if (!$this->userLoaded) {
            $id = $this->session->userId();
            $user = $id !== null ? $this->users->find($id) : null;
            if ($user !== null && (int) $user['session_version'] !== $this->session->userVersion()) {
                // The password changed since this session logged in.
                $this->session->logout();
                $user = null;
            }
            $this->currentUser = $user;
            $this->userLoaded = true;
        }
        return $this->currentUser;
    }

    /** Drops the cached user so the next user() call reads the row again (after login, logout or an edit). */
    public function forgetUser(): void
    {
        $this->userLoaded = false;
        $this->currentUser = null;
    }

    /**
     * Renders a full page. Every template also gets the current user, the CSRF
     * token for its forms, the one-time flash message and a default title.
     * @param array<string,mixed> $vars
     */
    public function page(string $template, array $vars = []): string
    {
        return $this->view->render($template, $vars + [
            'user' => $this->user(),
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->flash(),
            'title' => 'SpamDam',
        ]);
    }

    /**
     * Emails a short system message (reset link, confirmation, security
     * notice) from SpamDam's own address. Returns false if it couldn't be
     * handed to sendmail; the reason is in the error log.
     */
    public function sendSystemMail(string $to, string $subject, string $body): bool
    {
        $msg = Composer::text(
            (string) $this->config->get('mail.from_address'),
            (string) $this->config->get('mail.from_name', 'SpamDam'),
            $to,
            $subject,
            $body,
            ['Auto-Submitted' => 'auto-generated']
        );
        try {
            return $this->sendmail->send([$to], (string) $this->config->get('mail.bounce_address'), $msg);
        } catch (\InvalidArgumentException $e) {
            error_log('spamdam: not sending "' . $subject . '": ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tells a user about a change to their account at the given address, so
     * they notice if someone else made it.
     * @param array<string,mixed> $user
     */
    public function sendSecurityNotice(array $user, string $to, string $subject, string $what): void
    {
        $body = "Hello {$user['username']},\n\n"
            . "$what\n\n"
            . "If this was you, you don't need to do anything.\n\n"
            . "If it wasn't, reset your password now at\n"
            . $this->config->baseUrl() . "/forgot\n"
            . "Resetting the password logs everyone out and cancels any pending change of forwarding address.\n";
        $this->sendSystemMail($to, $subject, $body);
    }

    /** The client's IP address, used for login throttling and flare rate limits. */
    public function clientIp(): string
    {
        // With mod_remoteip configured, REMOTE_ADDR is already the real client.
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}
