<?php

namespace App\Exceptions;

use App\Enums\UpstreamFailure;
use Exception;

/**
 * Stored with the failed job in place of the SDK exception, which carries the
 * request and its API key header.
 */
class ProfileRefreshFailed extends Exception
{
    public static function after(UpstreamFailure $failure, int $failures): self
    {
        return new self("Gave up after {$failures} upstream failure(s): {$failure->value}");
    }
}
