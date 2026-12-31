<?php

namespace App\Enums;

use App\Exceptions\InvalidProfileResponse;
use OnlyFansAPI\Core\Exceptions\APIException;

enum UpstreamFailure: string
{
    case RateLimited = 'rate_limited';
    case Unreachable = 'unreachable';
    case ServerError = 'server_error';
    case NotFound = 'not_found';
    case Rejected = 'rejected';
    case InvalidResponse = 'invalid_response';

    public static function fromException(APIException|InvalidProfileResponse $exception): self
    {
        if ($exception instanceof InvalidProfileResponse) {
            return self::InvalidResponse;
        }

        return match (true) {
            $exception->status === null, $exception->status === 408 => self::Unreachable,
            $exception->status === 429 => self::RateLimited,
            $exception->status === 409, $exception->status >= 500 => self::ServerError,
            $exception->status === 404 => self::NotFound,
            default => self::Rejected,
        };
    }

    /**
     * How many times one job may fail this way before it gives up. Timeouts get
     * fewer tries than server errors because each one holds a worker for longer.
     * The rest will not be fixed by asking again.
     */
    public function maxFailures(): int
    {
        return match ($this) {
            self::RateLimited => 10,
            self::ServerError => 5,
            self::Unreachable => 3,
            self::NotFound, self::Rejected, self::InvalidResponse => 1,
        };
    }
}
