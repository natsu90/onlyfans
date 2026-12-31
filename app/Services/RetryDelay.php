<?php

namespace App\Services;

class RetryDelay
{
    /**
     * Get a random delay between half and all of the doubled base, so that jobs
     * that failed together do not retry together.
     */
    public function seconds(int $failures): int
    {
        $ceiling = (int) min(
            config('profiles.retry_max_seconds'),
            config('profiles.retry_base_seconds') * 2 ** min($failures - 1, 16),
        );

        return random_int(max(1, intdiv($ceiling, 2)), max(1, $ceiling));
    }
}
