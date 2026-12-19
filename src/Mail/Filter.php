<?php
declare(strict_types=1);

namespace SpamDam\Mail;

use SpamDam\Config;
use SpamDam\Repo\AddressRepo;
use SpamDam\Repo\DeliveryRepo;
use SpamDam\Repo\FlareRepo;
use SpamDam\Validate;

/**
 * Postfix pipe(8) delivery agent logic. Returns a sysexits(3) code:
 * 0 delivered/handled, 67 unknown user (bounce), 75 temporary failure (retry).
 */
final class Filter
{
    public const EX_OK = 0;
    public const EX_NOUSER = 67;
    public const EX_TEMPFAIL = 75;

    /**
     * What happened to the last message handled ('forwarded', 'flare-offered',
     * 'discarded-expired', ...). The same value goes into deliveries.disposition.
     */
    public string $lastDisposition = '';

    public function __construct(
        private Config $config,
        private AddressRepo $addresses,
        private DeliveryRepo $deliveries,
        private FlareRepo $flares,
        private Sendmail $sendmail,
        private ?\DateTimeImmutable $now = null,
    ) {
    }

    /**
     * Handles one message for one recipient.
     * @param string $recipient the SpamDam address Postfix is delivering to
     * @param string $sender the envelope sender ('' for bounces)
     * @param string $raw the whole message as received
     */
    public function handle(string $recipient, string $sender, string $raw): int
    {
        $recipient = strtolower(trim($recipient));
        $row = $this->findAddress($recipient);
        if ($row === null) {
            $this->lastDisposition = 'unknown';
            return self::EX_NOUSER;
        }

        $message = Message::parse($raw);
        $today = ($this->now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        // An expired address behaves like a disabled one, whatever its state says.
        $state = $row['state'];
        if ($row['expires_on'] !== null && $row['expires_on'] < $today) {
            $state = 'disabled';
        }

        switch ($state) {
            case 'active':
                // Forward to the owner. If sendmail fails, Postfix keeps the
                // message and retries later.
                $ok = $this->forward($row, $sender, $message);
                $disposition = $ok ? 'forwarded' : 'tempfail';
                break;
            case 'webform':
                // Drop the message, but tell the sender how to reach the owner.
                $disposition = $this->offerFlare($row, $sender, $message);
                $ok = true;
                break;
            default:
                // Disabled or expired: accept and drop silently. Postfix only
                // passes known addresses to us, and a bounce here would be backscatter.
                $disposition = 'discarded' . ($state !== $row['state'] ? '-expired' : '');
                $ok = true;
        }
        $this->lastDisposition = $disposition;

        // The message has been dealt with. A failure from here on must not make
        // Postfix retry, or the owner gets the same message again on every retry.
        if ($ok) {
            try {
                $this->addresses->recordHit((int) $row['id'], $today);
                $this->log($row, $disposition, $sender, $message, $raw);
            } catch (\Throwable $e) {
                error_log('spamdam-filter: delivered, but could not record it: ' . $e->getMessage());
            }
        }
        return $ok ? self::EX_OK : self::EX_TEMPFAIL;
    }

    /**
     * Exact match first. If Postfix's recipient_delimiter is in use, Postfix
     * accepts user+ext@domain when user@domain exists, so fall back to that.
     * @return array<string,mixed>|null
     */
    private function findAddress(string $recipient): ?array
    {
        $row = $this->addresses->findForDelivery($recipient);
        $delim = (string) $this->config->get('mail.recipient_delimiter', '+');
        $at = strrpos($recipient, '@');
        if ($row !== null || $delim === '' || $at === false) {
            return $row;
        }
        $local = substr($recipient, 0, $at);
        $domain = substr($recipient, $at);
        // Postfix allows several delimiter characters; it splits at the first one found.
        $cut = strcspn($local, $delim);
        if ($cut === 0 || $cut === strlen($local)) {
            return null;
        }
        return $this->addresses->findForDelivery(substr($local, 0, $cut) . $domain);
    }

    /**
     * Sends the message on to the owner's real address, marked with
     * X-SpamDam-* headers and, if configured, a subject tag and a footer.
     * Returns false when sendmail fails.
     * @param array<string,mixed> $row
     */
    private function forward(array $row, string $sender, Message $message): bool
    {
        $address = $row['address'];
        // Drop X-SpamDam-* headers that came with the message, so the sender
        // can't fake the ones that the owner's mail filters rely on.
        $out = $message->withoutHeadersStartingWith('X-SpamDam-')->withHeader('X-SpamDam-Address', $address);
        if ($sender !== '') {
            $out = $out->withHeader('X-SpamDam-Original-Sender', Validate::headerText($sender, 254));
        }
        if ($this->config->get('mail.tag_subject', true)) {
            // Same tag as the original SpamDam: [SD:local@firstlabel]
            $short = preg_replace('/(@[^.]+)\..*/', '$1', $address);
            $out = $out->withSubjectPrefix("[SD:$short]");
        }
        if ($this->config->get('mail.add_footer', true)) {
            $footer = "------------------------\n"
                . "Sent to $address\n"
                . 'Edit forwarding: ' . $this->config->baseUrl() . '/addresses/' . $row['id'] . "/edit\n";
            if ($row['description'] !== '') {
                $footer .= 'Description: ' . $row['description'] . "\n";
            }
            $out = $out->withFooter($footer);
        }
        // The envelope sender is SpamDam's bounce address, not the original
        // sender, so SPF passes and delivery failures come back to the admin.
        return $this->sendmail->send(
            [$row['owner_email']],
            (string) $this->config->get('mail.bounce_address'),
            $out->toString()
        );
    }

    /**
     * For a "bounce with form" address: drops the message and, at most once
     * per sender every autoreply_interval_days, emails the sender a link to
     * the flare form. Senders that can't or shouldn't get a reply (bounces,
     * mailing lists, spam, senders that SPF/DKIM didn't verify, too many
     * today) are skipped. Returns the disposition.
     * @param array<string,mixed> $row
     */
    private function offerFlare(array $row, string $sender, Message $message): string
    {
        $sender = trim($sender);
        if ($sender === '' || Validate::email($sender) === null || preg_match('/^(mailer-daemon|postmaster)@/i', $sender)) {
            return 'discarded-nosender';
        }
        if ($this->isAutomated($message)) {
            return 'discarded-automated';
        }
        // Spammers forge envelope senders. Only reply when this server's own
        // SPF or DKIM check vouched for the sender's domain, so SpamDam never
        // sends backscatter to someone who didn't write to us.
        $ids = $this->config->get('mail.authserv_id', []);
        $ids = is_array($ids) ? array_values(array_map('strval', $ids)) : [(string) $ids];
        if (AuthResults::verifiedSender($message, $ids, $sender) === null) {
            return 'discarded-unverified';
        }
        $cap = (int) $this->config->get('mail.autoreply_daily_cap', 50);
        if ($this->flares->issuedToday((int) $row['id']) >= $cap) {
            return 'discarded-cap';
        }
        $interval = (int) $this->config->get('mail.autoreply_interval_days', 7);
        if (!$this->flares->claimAutoreply((int) $row['id'], $sender, $interval)) {
            return 'discarded-repeat';
        }

        $ttl = (int) $this->config->get('mail.flare_ttl_days', 7);
        $token = $this->flares->issue((int) $row['id'], $ttl);
        $url = $this->config->baseUrl() . '/flare?t=' . rawurlencode($token);

        // Quote a few headers so the sender knows which message this is about.
        $summary = [];
        foreach (['From', 'To', 'Subject', 'Date'] as $h) {
            $v = $message->header($h);
            if ($v !== null) {
                $summary[] = "  $h: " . Validate::headerText($v, 200);
            }
        }

        $body = "We're sorry. The email address {$row['address']} is no longer accepting\n"
            . "mail, so the message below was not delivered:\n\n"
            . implode("\n", $summary) . "\n\n"
            . "If you have a more recent address for this person, please use it.\n\n"
            . "If you need to get a short message through, you can enter it at\n"
            . "$url\n"
            . "and it will be forwarded to them. This link works for $ttl days.\n\n"
            . "Sorry for the inconvenience.\n";

        $extra = ['Auto-Submitted' => 'auto-replied', 'X-SpamDam-Address' => $row['address']];
        // Thread the reply under the original, if its Message-ID looks sane.
        $msgId = $message->header('Message-ID');
        if ($msgId !== null && preg_match('/^<[^<>\s]+>$/', $msgId)) {
            $extra['In-Reply-To'] = $msgId;
            $extra['References'] = $msgId;
        }
        $reply = Composer::text(
            (string) $this->config->get('mail.from_address'),
            (string) $this->config->get('mail.from_name', 'SpamDam'),
            $sender,
            'Returned mail (automatic reply courtesy of SpamDam)',
            $body,
            $extra
        );
        // RFC 3834: automatic replies go to the envelope sender, from the null sender.
        return $this->sendmail->send([$sender], '', $reply) ? 'flare-offered' : 'flare-failed';
    }

    /**
     * True for mail that must not get an autoreply (RFC 3834): other
     * autoreplies, bulk and mailing list mail, and mail flagged as spam.
     */
    private function isAutomated(Message $m): bool
    {
        $auto = $m->header('Auto-Submitted');
        if ($auto !== null && strtolower($auto) !== 'no') {
            return true;
        }
        $prec = strtolower((string) $m->header('Precedence'));
        if (in_array($prec, ['bulk', 'junk', 'list'], true)) {
            return true;
        }
        if ($m->header('List-Id') !== null || $m->header('List-Unsubscribe') !== null) {
            return true;
        }
        return strtoupper((string) $m->header('X-Spam-Flag')) === 'YES';
    }

    /**
     * Writes the mail log row, keeping as much as the address's logging level
     * allows. With 'spool', messages over retention.raw_message_max_bytes are
     * logged without their content and marked '-toobig'.
     * @param array<string,mixed> $row
     */
    private function log(array $row, string $disposition, string $sender, Message $message, string $raw): void
    {
        if ($row['logging'] === 'none') {
            return;
        }
        $entry = [
            'address_id' => (int) $row['id'],
            'disposition' => $disposition,
            'envelope_sender' => $sender,
            'header_from' => (string) $message->header('From'),
            'subject' => (string) $message->header('Subject'),
        ];
        if ($row['logging'] === 'headers' || $row['logging'] === 'spool') {
            $entry['headers'] = $message->headerBlock();
        }
        if ($row['logging'] === 'spool') {
            $cap = (int) $this->config->get('retention.raw_message_max_bytes', 10 * 1024 * 1024);
            $entry['raw_message'] = strlen($raw) <= $cap ? $raw : null;
            if ($entry['raw_message'] === null) {
                $entry['disposition'] .= '-toobig';
            }
        }
        $this->deliveries->record($entry);
    }
}
