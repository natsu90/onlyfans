<?php

namespace App\Providers;

use App\Services\OnlyFans\WorkloadUpstream;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use OnlyFansAPI\Client;
use Psr\Http\Message\ResponseInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * The SDK needs "http_errors" disabled: with Guzzle's default it reports every
     * 4xx and 5xx response as a connection error, hiding rate limits from callers.
     * It also crashes on error responses without a JSON body, so those get one here.
     */
    public function register(): void
    {
        $this->app->bind('onlyfansapi.handler', fn (Application $app): HandlerStack => HandlerStack::create(
            config('services.onlyfansapi.fake') && ! $app->isProduction() ? $app->make(WorkloadUpstream::class) : null
        ));

        $this->app->singleton(Client::class, function (Application $app): Client {
            $handler = $app->make('onlyfansapi.handler');
            $handler->push(Middleware::mapResponse(
                fn (ResponseInterface $response): ResponseInterface => $response->getStatusCode() >= 400 && ! json_validate((string) $response->getBody())
                    ? $response->withBody(Utils::streamFor('{}'))
                    : $response
            ));

            return new Client(
                apiKey: (string) config('services.onlyfansapi.key'),
                requestOptions: [
                    'transporter' => new GuzzleClient([
                        'handler' => $handler,
                        'http_errors' => false,
                        'connect_timeout' => config('services.onlyfansapi.connect_timeout'),
                    ]),
                ],
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
