<?php

namespace Tests\Concerns;

use App\Libraries\WebexApi;
use App\Libraries\WebexApiClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Replaces the Webex API with queued responses and records the requests sent to it.
 */
trait FakesWebex
{
    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $requests = [];

    /**
     * @param  array<int, Response|\Throwable>  $responses
     */
    private function fakeWebex(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));

        $this->app->bind(WebexApi::class, function ($app, array $parameters) use ($stack) {
            $api = new WebexApi($parameters['tenant']);
            $api->client = new WebexApiClient(new GuzzleClient(['handler' => $stack]), 'webex-token');

            return $api;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function webexResponse(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(int $index): array
    {
        return json_decode((string) $this->requests[$index]['request']->getBody(), true);
    }

    /**
     * @return array<int, string>
     */
    private function methods(): array
    {
        return array_map(fn (array $entry) => $entry['request']->getMethod(), $this->requests);
    }
}
