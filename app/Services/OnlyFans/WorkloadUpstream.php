<?php

namespace App\Services\OnlyFans;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Psr\Http\Message\RequestInterface;

/**
 * Stands in for the API during workload:run. The busy account is rate limited
 * until a set time, one steady profile gets a single empty HTTP 500, and every
 * other request succeeds in the changed response format.
 */
class WorkloadUpstream
{
    public const string RATE_LIMITED_UNTIL_KEY = 'workload:rate-limited-until';

    private const int LATENCY_MILLISECONDS = 150;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        Sleep::for(self::LATENCY_MILLISECONDS)->milliseconds();

        $username = basename($request->getUri()->getPath());
        [, , $account] = explode('-', $username);
        Cache::increment(self::callsKey($account));

        return Create::promiseFor(match (true) {
            $account === 'busy' && microtime(true) < (float) Cache::get(self::RATE_LIMITED_UNTIL_KEY) => new Response(429, [], '{}'),
            str_ends_with($username, 'steady-03') && Cache::add("workload:failed-once:{$username}", true, 600) => new Response(500),
            default => new Response(200, [], '{"profile":{"likes":121000},"revision":11}'),
        });
    }

    public static function callsKey(string $account): string
    {
        return "workload:calls:{$account}";
    }
}
