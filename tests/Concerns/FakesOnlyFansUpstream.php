<?php

namespace Tests\Concerns;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Throwable;

trait FakesOnlyFansUpstream
{
    private function fakeUpstream(Response|Throwable ...$responses): MockHandler
    {
        $upstream = new MockHandler($responses);
        $this->app->instance('onlyfansapi.handler', HandlerStack::create($upstream));

        return $upstream;
    }

    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__."/../Fixtures/OnlyFans/{$name}.json");
    }
}
