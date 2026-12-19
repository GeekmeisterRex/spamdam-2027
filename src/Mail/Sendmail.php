<?php
declare(strict_types=1);

namespace SpamDam\Mail;

use SpamDam\Validate;

/**
 * Hands a message to Postfix through its sendmail binary. Arguments are
 * passed as an array, so no shell is involved and nothing is ever quoted.
 */
class Sendmail
{
    public function __construct(private string $path = '/usr/sbin/sendmail')
    {
    }

    /**
     * @param list<string> $recipients
     * @param string $envelopeFrom an address, or '' for the null sender
     */
    public function send(array $recipients, string $envelopeFrom, string $message): bool
    {
        // -i: a line with a single "." doesn't end the message.
        // -f: envelope sender ("<>" is the null sender, used for autoreplies).
        // --: everything after it is a recipient, never an option.
        $args = [$this->path, '-i', '-f', $envelopeFrom === '' ? '<>' : $this->checked($envelopeFrom), '--'];
        foreach ($recipients as $r) {
            $args[] = $this->checked($r);
        }
        $proc = proc_open($args, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
        // Write the message, then read both output pipes so sendmail can't
        // block on a full pipe before it exits.
        fwrite($pipes[0], $message);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            error_log("spamdam: sendmail exited $code: " . trim((string) $err));
        }
        return $code === 0;
    }

    /** Validates an address before it goes on the command line, as a second line of defence. */
    private function checked(string $address): string
    {
        $ok = Validate::email($address);
        if ($ok === null) {
            throw new \InvalidArgumentException('Refusing to pass an invalid address to sendmail');
        }
        return $ok;
    }
}
