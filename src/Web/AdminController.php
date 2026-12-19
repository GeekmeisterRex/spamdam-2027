<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Validate;

final class AdminController extends Controller
{
    public function users(): Response
    {
        $this->requireAdmin();
        return $this->render('admin/users', ['title' => 'Users', 'users' => $this->app->users->all()]);
    }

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

    public function editForm(int $id): Response
    {
        $this->requireAdmin();
        $row = $this->app->users->find($id) ?? throw new HttpError(404, 'User not found.');
        return $this->render('admin/user_form', [
            'title' => 'Edit user', 'id' => $id, 'form' => $row, 'domains' => $this->app->config->domains(),
        ]);
    }

    public function update(int $id): Response
    {
        $me = $this->requireAdmin();
        $this->app->users->find($id) ?? throw new HttpError(404, 'User not found.');
        [$data, $errors] = $this->validate($id);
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
        }
        return $this->redirect('/admin/users', 'Updated ' . $data['username'] . '.');
    }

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

    public function log(): Response
    {
        $this->requireAdmin();
        return $this->render('admin/log', ['title' => 'Mail log (all users)', 'rows' => $this->app->deliveries->all()]);
    }

    /** @return array{0: array<string,mixed>, 1: list<string>} */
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
        if (!preg_match('/^[a-z][a-z0-9]{0,31}$/', $data['prefix'])) {
            $errors[] = 'The address prefix should be letters and digits, starting with a letter.';
        }
        if (!in_array($data['domain'], $this->app->config->domains(), true)) {
            $errors[] = 'Pick one of the configured domains.';
        }
        foreach (['username' => $data['username'], 'email' => $data['email']] as $field => $value) {
            $other = $field === 'email' ? $this->app->users->findByEmail($value) : $this->app->users->findByLogin($value);
            if ($other !== null && (int) $other['id'] !== $id && strcasecmp((string) $other[$field], $value) === 0) {
                $errors[] = "That $field is already in use.";
            }
        }
        return [$data, $errors];
    }
}
