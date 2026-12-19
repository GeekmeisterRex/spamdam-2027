<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Mail\Composer;
use SpamDam\Tokens;
use SpamDam\Validate;

final class AuthController extends Controller
{
    public function loginForm(): Response
    {
        if ($this->app->user() !== null) {
            return $this->redirect('/');
        }
        return $this->render('login', ['title' => 'Log in']);
    }

    public function login(): Response
    {
        $login = $this->post('login');
        $user = $this->app->auth->attempt($login, (string) ($_POST['password'] ?? ''), $this->app->clientIp());
        if ($user === null) {
            $msg = $this->app->auth->isThrottled($login, $this->app->clientIp())
                ? 'Too many failed attempts. Wait a few minutes and try again.'
                : 'That email/username and password did not match.';
            return $this->render('login', ['title' => 'Log in', 'error' => $msg, 'login' => $login], 401);
        }
        $this->app->session->login((int) $user['id']);
        $this->app->forgetUser();
        return $this->redirect('/');
    }

    public function logout(): Response
    {
        $this->app->session->logout();
        $this->app->forgetUser();
        return $this->redirect('/login', 'You are logged out.');
    }

    public function forgotForm(): Response
    {
        return $this->render('forgot', ['title' => 'Reset password']);
    }

    public function forgot(): Response
    {
        $email = Validate::email($this->post('email'));
        $done = 'If that address has an account, a reset link is on its way. It works for one hour.';
        if ($email === null || $this->app->auth->isThrottled('reset:' . $email, $this->app->clientIp())) {
            return $this->redirect('/login', $done);
        }
        // Counts toward throttling so the form can't be used to flood someone's inbox.
        $this->app->db->prepare('INSERT INTO login_attempts (identifier, ip) VALUES (?, ?)')
            ->execute(['reset:' . strtolower($email), $this->app->clientIp()]);

        $user = $this->app->users->findByEmail($email);
        if ($user !== null) {
            $token = Tokens::generate();
            $this->app->db->prepare(
                'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)'
            )->execute([(int) $user['id'], Tokens::hash($token)]);
            $url = $this->app->config->baseUrl() . '/reset?t=' . rawurlencode($token);
            $body = "Someone (hopefully you) asked to reset the SpamDam password for {$user['username']}.\n\n"
                . "To choose a new password, open this link within the next hour:\n$url\n\n"
                . "If you didn't ask for this, you can ignore this message.\n";
            $msg = Composer::text(
                (string) $this->app->config->get('mail.from_address'),
                (string) $this->app->config->get('mail.from_name', 'SpamDam'),
                $user['email'],
                'Reset your SpamDam password',
                $body,
                ['Auto-Submitted' => 'auto-generated']
            );
            $this->app->sendmail->send([$user['email']], (string) $this->app->config->get('mail.bounce_address'), $msg);
        }
        return $this->redirect('/login', $done);
    }

    public function resetForm(): Response
    {
        $token = $this->query('t');
        if ($this->findReset($token) === null) {
            throw new HttpError(400, 'This reset link is invalid or has expired.');
        }
        return $this->render('reset', ['title' => 'Choose a new password', 'token' => $token]);
    }

    public function reset(): Response
    {
        $token = $this->post('token');
        $row = $this->findReset($token);
        if ($row === null) {
            throw new HttpError(400, 'This reset link is invalid or has expired.');
        }
        $error = $this->passwordProblem((string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''));
        if ($error !== null) {
            return $this->render('reset', ['title' => 'Choose a new password', 'token' => $token, 'error' => $error], 422);
        }
        $this->app->users->setPassword((int) $row['user_id'], (string) $_POST['password']);
        $this->app->db->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
            ->execute([(int) $row['user_id']]);
        $this->app->session->logout();
        return $this->redirect('/login', 'Password changed. You can log in now.');
    }

    public function accountForm(): Response
    {
        $user = $this->requireUser();
        return $this->render('account', ['title' => 'My account', 'form' => $user]);
    }

    public function account(): Response
    {
        $user = $this->requireUser();
        $form = [
            'first_name' => Validate::headerText($this->post('first_name'), 64),
            'last_name' => Validate::headerText($this->post('last_name'), 64),
            'email' => $this->post('email'),
        ];
        $errors = [];
        $email = Validate::email($form['email']);
        if ($email === null) {
            $errors[] = 'Enter a valid forwarding email address.';
        } elseif (strcasecmp($email, $user['email']) !== 0 && $this->app->users->findByEmail($email) !== null) {
            $errors[] = 'Another account already uses that email address.';
        }
        if (in_array(strtolower((string) substr(strrchr((string) $email, '@') ?: '', 1)), $this->app->config->domains(), true)) {
            $errors[] = 'Your forwarding address can\'t be on a SpamDam domain.';
        }
        $newPass = (string) ($_POST['new_password'] ?? '');
        $needsCurrent = $newPass !== '' || strcasecmp((string) $email, $user['email']) !== 0;
        if ($needsCurrent && !$this->app->auth->verify($user, (string) ($_POST['current_password'] ?? ''))) {
            $errors[] = 'Enter your current password to change your email address or password.';
        }
        if ($newPass !== '') {
            $p = $this->passwordProblem($newPass, (string) ($_POST['new_password2'] ?? ''));
            if ($p !== null) {
                $errors[] = $p;
            }
        }
        if ($errors) {
            return $this->render('account', ['title' => 'My account', 'form' => $form + $user, 'errors' => $errors], 422);
        }
        $this->app->users->update((int) $user['id'], ['first_name' => $form['first_name'], 'last_name' => $form['last_name'], 'email' => $email]);
        if ($newPass !== '') {
            $this->app->users->setPassword((int) $user['id'], $newPass);
            $this->app->session->login((int) $user['id']);
        }
        return $this->redirect('/account', 'Account updated.');
    }

    public static function passwordProblem(string $p, string $confirm): ?string
    {
        if (mb_strlen($p) < 10) {
            return 'Use a password of at least 10 characters.';
        }
        if (strlen($p) > 1024) {
            return 'That password is too long.';
        }
        if ($p !== $confirm) {
            return 'The two passwords don\'t match.';
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function findReset(string $token): ?array
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }
        $st = $this->app->db->prepare(
            'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
        );
        $st->execute([Tokens::hash($token)]);
        return $st->fetch() ?: null;
    }
}
