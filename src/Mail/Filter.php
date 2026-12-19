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
        $state = $row['state'];
        if ($row['expires_on'] !== null && $row['expires_on'] < $today) {
            $state = 'disabled';
        }

        switch ($state) {
            case 'active':
                $ok = $this->forward($row, $sender, $message);
                $disposition = $ok ? 'forwarded' : 'tempfail';
                break;
            case 'webform':
                $disposition = $this->offerFlare($row, $sender, $message);
                $ok = true;
                break;
            default:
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

    /** @param array<string,mixed> $row */
    private function forward(array $row, string $sender, Message $message): bool
    {
        $address = $row['address'];
        $out = $message->withHeader('X-SpamDam-Address', $address);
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
        return $this->sendmail->send(
            [$row['owner_email']],
            (string) $this->config->get('mail.bounce_address'),
            $out->toString()
        );
    }

    /** @param array<string,mixed> $row */
    private function offerFlare(array $row, string $sender, Message $message): string
    {
        $sender = trim($sender);
        if ($sender === '' || Validate::email($sender) === null || preg_match('/^(mailer-daemon|postmaster)@/i', $sender)) {
            return 'discarded-nosender';
        }
        if ($this->isAutomated($message)) {
            return 'discarded-automated';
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

    /** @param array<string,mixed> $row */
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
