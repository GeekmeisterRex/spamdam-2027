<?php
declare(strict_types=1);

namespace SpamDam\Web;

/**
 * Thrown by controllers to stop and show an error page with this status
 * (403, 404, ...). App::run() catches it; the message is shown to the user.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
