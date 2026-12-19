<?php
declare(strict_types=1);

namespace SpamDam\Web;

/**
 * Thrown to redirect from deep inside a request, e.g. to /login when a page
 * needs a signed-in user. App::run() turns it into a 303 response.
 */
final class RedirectException extends \RuntimeException
{
    public function __construct(public readonly string $location)
    {
        parent::__construct('redirect');
    }
}
