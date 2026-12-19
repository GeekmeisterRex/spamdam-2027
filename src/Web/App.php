<?php
declare(strict_types=1);

namespace SpamDam\Web;

use PDO;
use SpamDam\Config;
use SpamDam\Database;
use SpamDam\Mail\Sendmail;
use SpamDam\Repo\AddressRepo;
use SpamDam\Repo\DeliveryRepo;
use SpamDam\Repo\FlareRepo;
use SpamDam\Repo\UserRepo;

/** Front controller: wires services and dispatches routes. */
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

    /** @var array<string,mixed>|null */
    private ?array $currentUser = null;
    private bool $userLoaded = false;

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
            error_log('spamdam: ' . $e);
            $response = new Response($this->page('error', ['title' => 'Error', 'message' => 'Something went wrong.']), 500);
        }
        $response->headers += [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];
        $response->send();
    }

    public function dispatch(string $method, string $path): Response
    {
        $auth = new AuthController($this);
        $addr = new AddressController($this);
        $admin = new AdminController($this);
        $flare = new FlareController($this);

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
            array_shift($args);
            try {
                return $handler(...array_map('intval', $args));
            } catch (RedirectException $r) {
                return Response::redirect($r->location);
            }
        }
        throw new HttpError($pathMatched ? 405 : 404, $pathMatched ? 'Method not allowed.' : 'Page not found.');
    }

    /** @return array<string,mixed>|null */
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

    public function forgetUser(): void
    {
        $this->userLoaded = false;
        $this->currentUser = null;
    }

    /** @param array<string,mixed> $vars */
    public function page(string $template, array $vars = []): string
    {
        return $this->view->render($template, $vars + [
            'user' => $this->user(),
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->flash(),
            'title' => 'SpamDam',
        ]);
    }

    public function clientIp(): string
    {
        // With mod_remoteip configured, REMOTE_ADDR is already the real client.
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}
