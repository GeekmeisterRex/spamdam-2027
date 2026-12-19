<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Repo\AddressRepo;
use SpamDam\Validate;

/**
 * A user's own disposable addresses (list, create, edit, delete) and their
 * mail log. Every lookup is limited to the signed-in user's rows.
 */
final class AddressController extends Controller
{
    /** GET / - the signed-in user's addresses. */
    public function index(): Response
    {
        $user = $this->requireUser();
        return $this->render('addresses/index', [
            'title' => 'My addresses',
            'addresses' => $this->app->addresses->listForUser((int) $user['id']),
        ]);
    }

    /**
     * GET /addresses/new. Suggests the user's prefix plus the next free number
     * (e.g. "shop1042"), like SpamDam 0.03 did.
     */
    public function newForm(): Response
    {
        $user = $this->requireUser();
        $n = $this->app->addresses->nextNumber();
        $form = [
            'local_part' => $user['prefix'] . $n,
            'domain' => $user['domain'],
            'state' => 'active',
            'logging' => 'stats',
            'expires_on' => '',
            'description' => '',
        ];
        return $this->render('addresses/form', $this->formVars($user, $form, null));
    }

    /** POST /addresses. */
    public function create(): Response
    {
        $user = $this->requireUser();
        [$data, $errors] = $this->validate($user, null);
        if ($errors) {
            return $this->render('addresses/form', $this->formVars($user, $data, null, $errors), 422);
        }
        $this->app->addresses->create((int) $user['id'], $data);
        return $this->redirect('/', 'Added ' . $data['address'] . '.');
    }

    /** GET /addresses/{id}/edit. The form edits local part and domain separately. */
    public function editForm(int $id): Response
    {
        $user = $this->requireUser();
        $row = $this->owned($id, $user);
        [$local, $domain] = explode('@', $row['address'], 2);
        $row['local_part'] = $local;
        $row['domain'] = $domain;
        return $this->render('addresses/form', $this->formVars($user, $row, $id));
    }

    /** POST /addresses/{id}. */
    public function update(int $id): Response
    {
        $user = $this->requireUser();
        $this->owned($id, $user); // 404 unless it's this user's address
        [$data, $errors] = $this->validate($user, $id);
        if ($errors) {
            return $this->render('addresses/form', $this->formVars($user, $data, $id, $errors), 422);
        }
        $this->app->addresses->update($id, (int) $user['id'], $data);
        return $this->redirect('/', 'Updated ' . $data['address'] . '.');
    }

    /** POST /addresses/{id}/delete. Postfix stops accepting mail for it right away. */
    public function delete(int $id): Response
    {
        $user = $this->requireUser();
        $row = $this->owned($id, $user);
        $this->app->addresses->delete($id, (int) $user['id']);
        return $this->redirect('/', 'Deleted ' . $row['address'] . '. Mail to it will now bounce.');
    }

    /** GET /log, optionally ?address={id} to show one address only. */
    public function log(): Response
    {
        $user = $this->requireUser();
        $addressId = ctype_digit($this->query('address')) ? (int) $this->query('address') : null;
        $address = $addressId !== null ? $this->owned($addressId, $user) : null;
        return $this->render('addresses/log', [
            'title' => 'Mail log',
            'address' => $address,
            'rows' => $this->app->deliveries->forUser((int) $user['id'], $addressId),
        ]);
    }

    /** GET /log/{id}: one delivery with its stored headers or message, if kept. */
    public function logEntry(int $id): Response
    {
        $user = $this->requireUser();
        $row = $this->app->deliveries->findOwned($id, (int) $user['id']);
        if ($row === null) {
            throw new HttpError(404, 'Log entry not found.');
        }
        return $this->render('addresses/log_entry', ['title' => 'Log entry', 'row' => $row]);
    }

    /**
     * The address row if it belongs to $user. Someone else's id gets the same
     * 404 as a missing one, so ids can't be probed.
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function owned(int $id, array $user): array
    {
        $row = $this->app->addresses->findOwned($id, (int) $user['id']);
        if ($row === null) {
            throw new HttpError(404, 'Address not found.');
        }
        return $row;
    }

    /**
     * Reads and checks the address form. Returns the cleaned data (with the
     * full 'address' added) and a list of error messages, empty when valid.
     * @param array<string,mixed> $user
     * @param int|null $id the address being edited, so it doesn't clash with itself
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    private function validate(array $user, ?int $id): array
    {
        $data = [
            'local_part' => $this->post('local_part'),
            'domain' => strtolower($this->post('domain')),
            'state' => $this->post('state'),
            'logging' => $this->post('logging'),
            'expires_on' => $this->post('expires_on'),
            'description' => Validate::headerText($this->post('description'), 255),
        ];
        $errors = [];
        $local = Validate::localPart($data['local_part']);
        if ($local === null) {
            $errors[] = 'The name before the @ can use letters, digits, dots, dashes, underscores, + and =.';
        } elseif (Validate::isReservedLocalPart($local, (string) $this->app->config->get('mail.recipient_delimiter', '+'))) {
            $errors[] = $local . ' is reserved for the server administrator. Pick another name.';
        }
        $allowed = $this->allowedDomains($user);
        if ($allowed === []) {
            $errors[] = 'Your account\'s domain is no longer enabled. Ask the administrator to update your account.';
        } elseif (!in_array($data['domain'], $allowed, true)) {
            $errors[] = 'Pick one of the listed domains.';
        }
        if (!in_array($data['state'], AddressRepo::STATES, true)) {
            $errors[] = 'Pick what should happen to mail.';
        }
        if (!in_array($data['logging'], AddressRepo::LOGGING, true)) {
            $errors[] = 'Pick a logging level.';
        }
        if ($data['expires_on'] !== '' && Validate::date($data['expires_on']) === null) {
            $errors[] = 'Use a valid expiry date, or leave it empty for never.';
        }
        $data['address'] = ($local ?? $data['local_part']) . '@' . $data['domain'];
        if (!$errors) {
            $existing = $this->app->addresses->findForDelivery($data['address']);
            if ($existing !== null && (int) $existing['id'] !== $id) {
                $errors[] = $data['address'] . ' is already taken.';
            }
        }
        return [$data, $errors];
    }

    /**
     * Domains the user may create addresses on: all configured domains for
     * admins, otherwise only the domain set on their account.
     * @param array<string,mixed> $user
     * @return list<string>
     */
    private function allowedDomains(array $user): array
    {
        $domains = $this->app->config->domains();
        if ((int) $user['is_admin']) {
            return $domains;
        }
        // A user's own domain must also be one of the configured ones. If it was
        // removed from the config, they get none rather than all of them.
        $own = strtolower((string) $user['domain']);
        return in_array($own, $domains, true) ? [$own] : [];
    }

    /**
     * Variables for templates/addresses/form.php; $id is null for a new address.
     * @param array<string,mixed> $user
     * @param array<string,mixed> $form
     * @param list<string> $errors
     * @return array<string,mixed>
     */
    private function formVars(array $user, array $form, ?int $id, array $errors = []): array
    {
        return [
            'title' => $id === null ? 'New address' : 'Edit address',
            'form' => $form,
            'id' => $id,
            'domains' => $this->allowedDomains($user),
            'errors' => $errors,
        ];
    }
}
