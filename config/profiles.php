<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retry Delays
    |--------------------------------------------------------------------------
    |
    | Delays double after each failure, starting at the base and stopping at the
    | maximum, and are then randomized so that jobs do not retry in step. Both
    | account cooldowns and individual job retries use these, in seconds.
    |
    */

    'retry_base_seconds' => (int) env('PROFILE_RETRY_BASE_SECONDS', 10),

    'retry_max_seconds' => (int) env('PROFILE_RETRY_MAX_SECONDS', 300),

    /*
    |--------------------------------------------------------------------------
    | Account Concurrency
    |--------------------------------------------------------------------------
    |
    | The most jobs one account may run at the same time. Keep this below the
    | number of workers so that one account can never occupy all of them.
    |
    */

    'max_concurrent_per_account' => (int) env('PROFILE_MAX_CONCURRENT_PER_ACCOUNT', 2),

];
