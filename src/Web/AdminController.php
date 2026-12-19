<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Validate;

/** Admin-only pages: manage user accounts and see the mail log of all users. */
final class AdminController extends Controller
{
    /** GET /admin/users. */
    public function users(): Response
    {
        $this->requireAdmin();
        return $this->render('admin/users', ['title' => 'Users', 'users' => $this->app->users->all()]);
    }

    /** GET /admin/users/new, with "disp" and the first configured domain as defaults. */
    public function newForm(): Response
    {
        $this->requireAdmin();
        $domains = $this->app->config->domains();
        return $this->render('admin/user_form', [
            'title' => 'Add user', 'id' => null, 'domains' => $domains,
            'form' => ['username' => '', 'email' => '', 'first_name' => '', 'last_name' => '',
                       'prefix' => 'disp', 'domain' => $domains[0] ?? '', 'is_admin' => 0],
        ]);
    }

    /** POST /admin/users. Admins set the first password; users can change it later. */
    public function create(): Response
    {
        $this->requireAdmin();
        [$data, $errors] = $this->validate(null);
        $p = AuthController::passwordProblem((string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''));
        if ($p !== null) {
            $errors[] = $p;
        }
        if ($errors) {
            return $this->render('admin/user_form', [
                'title' => 'Add user', 'id' => null, 'form' => $data, 'errors' => $errors,
                'domains' => $this->app->config->domains(),
            ], 422);
        }
        $this->app->users->create($data, (string) $_POST['password']);
        return $this->redirect('/admin/users', 'Added user ' . $data['username'] . '.');
    }

    /** GET /admin/users/{id}/edit. */
    public function editForm(int $id): Response
    {
        $this->requireAdmin();
        $row = $this->app->users->find($id) ?? throw new HttpError(404, 'User not found.');
        return $this->render('admin/user_form', [
            'title' => 'Edit user', 'id' => $id, 'form' => $row, 'domains' => $this->app->config->domains(),
        ]);
    }

    /** POST /admin/users/{id}. The password fields are optional here; empty keeps it. */
    public function update(int $id): Response
    {
        $me = $this->requireAdmin();
        $before = $this->app->users->find($id) ?? throw new HttpError(404, 'User not found.');
        [$data, $errors] = $this->validate($id);
        // Stops the last admin from locking everyone out of the admin pages.
        if ($id === (int) $me['id'] && !$data['is_admin']) {
            $errors[] = 'You can\'t remove your own admin rights.';
        }
        $newPass = (string) ($_POST['password'] ?? '');
        if ($newPass !== '') {
            $p = AuthController::passwordProblem($newPass, (string) ($_POST['password2'] ?? ''));
            if ($p !== null) {
                $errors[] = $p;
            }
        }
        if ($errors) {
            return $this->render('admin/user_form', [
                'title' => 'Edit user', 'id' => $id, 'form' => $data, 'errors' => $errors,
                'domains' => $this->app->config->domains(),
            ], 422);
        }
        $this->app->users->update($id, $data);
        if ($newPass !== '') {
            // Ends the user's sessions. If admins reset their own password here, keep this session.
            $this->app->users->setPassword($id, $newPass);
            if ($id === (int) $me['id']) {
                $fresh = $this->app->users->find($id);
                $this->app->session->login($id, (int) ($fresh['session_version'] ?? 0));
                $this->app->forgetUser();
            }
            $target = $this->app->users->find($id);
            if ($target !== null) {
                $this->app->sendSecurityNotice($target, (string) $target['email'], 'Your SpamDam password was changed',
                    'An administrator (' . $me['username'] . ') just set a new password for your SpamDam account.');
            }
        }
        // Tell the old address, which no longer gets the user's mail, as the
        // user's own confirmed change does.
        if (strcasecmp((string) $before['email'], (string) $data['email']) !== 0) {
            $this->app->sendSecurityNotice($before, (string) $before['email'], 'Your SpamDam forwarding address changed',
                'An administrator (' . $me['username'] . ') changed your SpamDam forwarding address. Mail to your '
                . 'SpamDam addresses now goes to ' . $data['email'] . ' instead of this address.');
        }
        return $this->redirect('/admin/users', 'Updated ' . $data['username'] . '.');
    }

    /**
     * POST /admin/users/{id}/delete. The database deletes the user's addresses,
     * logs and links with it (ON DELETE CASCADE).
     */
    public function delete(int $id): Response
    {
        $me = $this->requireAdmin();
        if ($id === (int) $me['id']) {
            throw new HttpError(400, 'You can\'t delete your own account.');
        }
        $row = $this->app->users->find($id) ?? throw new HttpError(404, 'User not found.');
        $this->app->users->delete($id);
        return $this->redirect('/admin/users', 'Deleted ' . $row['username'] . ' and all of their addresses.');
    }

    /** GET /admin/log: the newest deliveries for every user. */
    public function log(): Response
    {
        $this->requireAdmin();
        return $this->render('admin/log', ['title' => 'Mail log (all users)', 'rows' => $this->app->deliveries->all()]);
    }

    /**
     * Reads and checks the user form. Returns the cleaned data and a list of
     * error messages, empty when valid.
     * @param int|null $id the user being edited, so their own name and email don't count as taken
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    private function validate(?int $id): array
    {
        $data = [
            'username' => strtolower($this->post('username')),
            'email' => $this->post('email'),
            'first_name' => Validate::headerText($this->post('first_name'), 64),
            'last_name' => Validate::headerText($this->post('last_name'), 64),
            'prefix' => strtolower($this->post('prefix')),
            'domain' => strtolower($this->post('domain')),
            'is_admin' => isset($_POST['is_admin']) ? 1 : 0,
        ];
        $errors = [];
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $data['username'])) {
            $errors[] = 'Usernames are 2-64 letters, digits, dots, dashes or underscores.';
        }
        $problem = Validate::forwardingProblem($data['email'], $this->app->config->domains());
        if ($problem !== null) {
            $errors[] = $problem;
        }
        // The prefix starts the suggested name for new addresses, e.g. disp1042.
        if (!preg_match('/^[a-z][a-z0-9]{0,31}$/', $data['prefix'])) {
            $errors[] = 'The address prefix should be letters and digits, starting with a letter.';
        }
        if (!in_array($data['domain'], $this->app->config->domains(), true)) {
            $errors[] = 'Pick one of the configured domains.';
        }
        // Username and email must each be unique. findByLogin() matches either
        // column, so compare the specific field before calling it a clash.
        foreach (['username' => $data['username'], 'email' => $data['email']] as $field => $value) {
            $other = $field === 'email' ? $this->app->users->findByEmail($value) : $this->app->users->findByLogin($value);
            if ($other !== null && (int) $other['id'] !== $id && strcasecmp((string) $other[$field], $value) === 0) {
                $errors[] = "That $field is already in use.";
            }
        }
        return [$data, $errors];
    }
}
