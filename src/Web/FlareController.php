<?php
declare(strict_types=1);

namespace SpamDam\Web;

use SpamDam\Mail\Composer;
use SpamDam\Validate;

/**
 * The public "flare" form. When an address is set to "bounce with form", the
 * filter bounces mail with a one-time link to this form, so a real person can
 * still get a short message through to the owner. No login needed: the token
 * in the link is the permission.
 */
final class FlareController extends Controller
{
    /** GET /flare?t=token. */
    public function form(): Response
    {
        $token = $this->query('t');
        if ($this->find($token) === null) {
            throw new HttpError(404, 'This link is invalid, has expired, or has already been used.');
        }
        return $this->render('flare', ['title' => 'Send a message', 'token' => $token, 'form' => []]);
    }

    /** POST /flare. Checks the form, uses up one use of the token and emails the owner. */
    public function send(): Response
    {
        $token = $this->post('token');
        $row = $this->find($token);
        if ($row === null) {
            throw new HttpError(404, 'This link is invalid, has expired, or has already been used.');
        }
        $form = [
            'sender' => $this->post('sender'),
            'subject' => Validate::headerText($this->post('subject'), 150),
            'message' => str_replace("\r\n", "\n", (string) ($_POST['message'] ?? '')),
        ];
        $errors = [];
        $sender = Validate::email($form['sender']);
        if ($sender === null) {
            $errors[] = 'Enter your email address so they can reply.';
        }
        if ($form['subject'] === '') {
            $errors[] = 'Enter a subject.';
        }
        if (trim($form['message']) === '' || mb_strlen($form['message']) > 5000) {
            $errors[] = 'Enter a message of up to 5,000 characters.';
        }
        // Bots fill in every field, people don't see this one.
        if ($this->post('website') !== '') {
            $errors[] = 'Message rejected.';
        }
        if ($errors) {
            return $this->render('flare', ['title' => 'Send a message', 'token' => $token, 'form' => $form, 'errors' => $errors], 422);
        }
        // Each link works mail.flare_max_uses times. consume() is atomic, so two
        // submissions at once can't both use the last one.
        $max = (int) $this->app->config->get('mail.flare_max_uses', 3);
        if (!$this->app->flares->consume((int) $row['token_id'], $max)) {
            throw new HttpError(404, 'This link has already been used.');
        }
        $body = "This message was sent through the SpamDam form for {$row['address']}.\n"
            . "SpamDam did not verify the sender address below.\n\n"
            . "From: $sender\n\n"
            . $form['message'] . "\n";
        // Sent from SpamDam's own address, not the visitor's, so SPF/DMARC pass.
        // Reply-To lets the owner answer the visitor directly.
        $msg = Composer::text(
            (string) $this->app->config->get('mail.from_address'),
            (string) $this->app->config->get('mail.from_name', 'SpamDam'),
            $row['owner_email'],
            "SpamDam flare <{$row['address']}>: {$form['subject']}",
            $body,
            ['Reply-To' => $sender, 'X-SpamDam-Address' => $row['address']]
        );
        $ok = $this->app->sendmail->send(
            [$row['owner_email']],
            (string) $this->app->config->get('mail.bounce_address'),
            $msg
        );
        if (!$ok) {
            throw new HttpError(503, 'We couldn\'t send your message just now. Please try again later.');
        }
        return $this->render('message', ['title' => 'Message sent', 'message' => 'Your message was sent. Thank you.']);
    }

    /**
     * The token row if the link still works: unexpired, uses left, and the
     * address still set to "bounce with form" and not expired.
     * @return array<string,mixed>|null
     */
    private function find(string $token): ?array
    {
        return $this->app->flares->findUsable($token, (int) $this->app->config->get('mail.flare_max_uses', 3));
    }
}
