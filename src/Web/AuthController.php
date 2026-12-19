<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Tokens;
use SpamDam\Validate;

/**
 * Logging in and out, password reset by email, and the "My account" page
 * (name, password, and forwarding address with email confirmation).
 */
final class AuthController extends Controller
{
    /** GET /login. Signed-in users go straight to their addresses. */
    public function loginForm(): Response
    {
        if ($this->app->user() !== null) {
            return $this->redirect('/');
        }
        return $this->render('login', ['title' => 'Log in']);
    }

    /** POST /login. On success starts the session and goes to the address list. */
    public function login(): Response
    {
        $login = $this->post('login');
        $user = $this->app->auth->attempt($login, (string) ($_POST['password'] ?? ''), $this->app->clientIp());
        if ($user === null) {
            // The same message for an unknown login and a wrong password, so the
            // form can't be used to find out which accounts exist.
            $msg = $this->app->auth->isThrottled($login, $this->app->clientIp())
                ? 'Too many failed attempts. Wait a few minutes and try again.'
                : 'That email/username and password did not match.';
            return $this->render('login', ['title' => 'Log in', 'error' => $msg, 'login' => $login], 401);
        }
        $this->app->session->login((int) $user['id'], (int) $user['session_version']);
        $this->app->forgetUser();
        return $this->redirect('/');
    }

    /** POST /logout (a POST so other sites can't log users out with a link). */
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

    /**
     * POST /forgot. Emails a one-hour reset link if the address belongs to an
     * account. The reply is the same either way, so it doesn't reveal accounts.
     */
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
            // Only the token's hash is stored; the token itself is only in the email.
            $token = Tokens::generate();
            $this->app->db->prepare(
                'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)'
            )->execute([(int) $user['id'], Tokens::hash($token)]);
            $url = $this->app->config->baseUrl() . '/reset?t=' . rawurlencode($token);
            $body = "Someone (hopefully you) asked to reset the SpamDam password for {$user['username']}.\n\n"
                . "To choose a new password, open this link within the next hour:\n$url\n\n"
                . "If you didn't ask for this, you can ignore this message.\n";
            $this->app->sendSystemMail((string) $user['email'], 'Reset your SpamDam password', $body);
        }
        return $this->redirect('/login', $done);
    }

    /** GET /reset?t=token, the link from the reset email. */
    public function resetForm(): Response
    {
        $token = $this->query('t');
        if ($this->findReset($token) === null) {
            throw new HttpError(400, 'This reset link is invalid or has expired.');
        }
        return $this->render('reset', ['title' => 'Choose a new password', 'token' => $token]);
    }

    /** POST /reset. Sets the new password and uses up every open reset link for the user. */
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
        // Mark this link used first, so two submissions of the same link can't both win.
        $st = $this->app->db->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL');
        $st->execute([(int) $row['id']]);
        if ($st->rowCount() !== 1) {
            throw new HttpError(400, 'This reset link is invalid or has expired.');
        }
        // Also ends every session the user has, wherever it is, and cancels the
        // user's other reset links and any pending forwarding-address change.
        $this->app->users->setPassword((int) $row['user_id'], (string) $_POST['password']);
        $this->app->session->logout();
        $user = $this->app->users->find((int) $row['user_id']);
        if ($user !== null) {
            $this->app->sendSecurityNotice($user, (string) $user['email'], 'Your SpamDam password was reset',
                'The password for your SpamDam account was just reset with a link sent to this address.');
        }
        return $this->redirect('/login', 'Password changed. You can log in now.');
    }

    /** GET /account. */
    public function accountForm(): Response
    {
        $user = $this->requireUser();
        return $this->render('account', ['title' => 'My account', 'form' => $user]);
    }

    /**
     * POST /account. Name changes apply at once. A new password or email
     * address needs the current password, and a new email address only takes
     * effect after it is confirmed from that inbox (see confirmEmail()).
     */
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
        $emailChanged = $email !== null && strcasecmp($email, (string) $user['email']) !== 0;
        $problem = Validate::forwardingProblem($form['email'], $this->app->config->domains());
        if ($problem !== null) {
            $errors[] = $problem;
        } elseif ($emailChanged && $this->app->users->findByEmail((string) $email) !== null) {
            $errors[] = 'Another account already uses that email address.';
        }
        $newPass = (string) ($_POST['new_password'] ?? '');
        $needsCurrent = $newPass !== '' || $emailChanged;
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
        $this->app->users->update((int) $user['id'], ['first_name' => $form['first_name'], 'last_name' => $form['last_name']]);
        $done = 'Account updated.';
        // The password goes first: setPassword() cancels pending address
        // changes, which must not include the one requested below.
        if ($newPass !== '') {
            // setPassword() bumps session_version, which ends every other session.
            // Log this one in again with the new version so it stays signed in.
            $this->app->users->setPassword((int) $user['id'], $newPass);
            $fresh = $this->app->users->find((int) $user['id']);
            $this->app->session->login((int) $user['id'], (int) ($fresh['session_version'] ?? 0));
            $this->app->forgetUser();
            $this->app->sendSecurityNotice($user, (string) $user['email'], 'Your SpamDam password was changed',
                'The password for your SpamDam account was just changed on the "My account" page.');
        }
        if ($emailChanged) {
            $this->sendEmailConfirmation($user, (string) $email);
            // Warn the current address too, in case someone else asked for this.
            $this->app->sendSecurityNotice($user, (string) $user['email'], 'Change of your SpamDam forwarding address',
                "Someone asked to forward your SpamDam mail to $email instead of this address.\n"
                . 'Nothing changes unless the link sent to that address is confirmed within 24 hours.');
            $done .= " To finish changing your forwarding address, open the link we sent to $email. It works for 24 hours.";
        }
        return $this->redirect('/account', $done);
    }

    /** GET /account/confirm-email?t=token, the link from the confirmation email. */
    public function confirmEmailForm(): Response
    {
        $token = $this->query('t');
        $row = $this->findEmailChange($token);
        if ($row === null) {
            throw new HttpError(400, 'This confirmation link is invalid, has expired or was already used.');
        }
        // A button rather than a plain GET, so mail scanners that open links don't confirm it.
        return $this->render('confirm_email', ['title' => 'Confirm your new address', 'token' => $token, 'email' => $row['new_email']]);
    }

    /** POST /account/confirm-email. Makes the confirmed address the user's forwarding address. */
    public function confirmEmail(): Response
    {
        $row = $this->findEmailChange($this->post('token'));
        if ($row === null) {
            throw new HttpError(400, 'This confirmation link is invalid, has expired or was already used.');
        }
        // Use up this link and any other pending ones for the user.
        $this->app->db->prepare('UPDATE email_changes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
            ->execute([(int) $row['user_id']]);
        // Email addresses are unique per account; check again, as time has passed since the request.
        $other = $this->app->users->findByEmail((string) $row['new_email']);
        if ($other !== null && (int) $other['id'] !== (int) $row['user_id']) {
            throw new HttpError(409, 'Another account started using that address in the meantime.');
        }
        $user = $this->app->users->find((int) $row['user_id']) ?? throw new HttpError(400, 'This confirmation link is invalid.');
        $this->app->users->update((int) $row['user_id'], ['email' => $row['new_email']]);
        // Tell the old address, which no longer gets the user's mail.
        $this->app->sendSecurityNotice($user, (string) $user['email'], 'Your SpamDam forwarding address changed',
            'Mail to your SpamDam addresses now goes to ' . $row['new_email'] . ' instead of this address.');
        return $this->render('message', ['title' => 'Address confirmed',
            'message' => 'Mail to your SpamDam addresses now goes to ' . $row['new_email'] . '.']);
    }

    /**
     * Emails a 24-hour confirmation link to the new address. Only the newest
     * request counts: older pending links are used up first.
     * @param array<string,mixed> $user
     */
    private function sendEmailConfirmation(array $user, string $email): void
    {
        $token = Tokens::generate();
        $this->app->db->prepare('UPDATE email_changes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
            ->execute([(int) $user['id']]);
        $this->app->db->prepare(
            'INSERT INTO email_changes (user_id, new_email, token_hash, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 DAY)'
        )->execute([(int) $user['id'], $email, Tokens::hash($token)]);
        $url = $this->app->config->baseUrl() . '/account/confirm-email?t=' . rawurlencode($token);
        $body = "Someone (hopefully you) asked SpamDam to forward the mail for {$user['username']} to this address.\n\n"
            . "To confirm, open this link within 24 hours and press the button:\n$url\n\n"
            . "If you didn't ask for this, ignore this message and nothing changes.\n";
        $this->app->sendSystemMail($email, 'Confirm your SpamDam forwarding address', $body);
    }

    /**
     * The pending, unexpired email_changes row for a token, or null.
     * Tokens are 43 characters; anything far longer is rejected before hashing.
     * @return array<string,mixed>|null
     */
    private function findEmailChange(string $token): ?array
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }
        $st = $this->app->db->prepare(
            'SELECT * FROM email_changes WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()'
        );
        $st->execute([Tokens::hash($token)]);
        return $st->fetch() ?: null;
    }

    /**
     * Why a new password can't be used, or null if it's fine. Also used by the
     * admin user pages. The upper limit stops very
     * long inputs from tying up the server; bcrypt only uses the first 72 bytes.
     */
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

    /**
     * The unused, unexpired password_resets row for a token, or null.
     * @return array<string,mixed>|null
     */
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
