<?php
declare(strict_types=1);

namespace SpamDam\Web;

final class RedirectException extends \RuntimeException
{
    public function __construct(public readonly string $location)
    {
        parent::__construct('redirect');
    }
}
