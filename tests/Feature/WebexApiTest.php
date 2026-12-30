<?php

namespace Tests\Feature;

use App\Exceptions\WebexRateLimitException;
use App\Libraries\WebexApi;
use App\Models\Tenant;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesWebex;
use Tests\TestCase;

class WebexApiTest extends TestCase
{
    use FakesWebex;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    private function api(): WebexApi
    {
        return app(WebexApi::class, ['tenant' => Tenant::factory()->withWebex()->create()]);
    }

    public function test_it_refuses_a_tenant_without_a_token(): void
    {
        $this->expectExceptionMessage('Webex configuration not found for tenant');

        new WebexApi(Tenant::factory()->create());
    }

    /**
     * @return array<string, array{string, array<int, mixed>, string, string}>
     */
    public static function calls(): array
    {
        return [
            'rooms' => ['getRooms', [], 'GET', 'v1/rooms?type=group'],
            'rooms with a maximum' => ['getRooms', ['group', 1000], 'GET', 'v1/rooms?type=group&max=1000'],
            'rooms of any type' => ['getRooms', [null], 'GET', 'v1/rooms'],
            'room' => ['getRoom', ['room'], 'GET', 'v1/rooms/room'],
            'memberships' => ['getRoomMemberships', ['room'], 'GET', 'v1/memberships?roomId=room&max=1000'],
            'leave' => ['deleteMembership', ['membership'], 'DELETE', 'v1/memberships/membership'],
            'person' => ['getPerson', ['person'], 'GET', 'v1/people/person'],
            'organization' => ['getOrganization', ['organization'], 'GET', 'v1/organizations/organization'],
            'messages' => ['getMessages', ['room', 3], 'GET', 'v1/messages?roomId=room&mentionedPeople=me&max=3'],
            'post' => ['postMessage', ['room', 'Bonjour'], 'POST', 'v1/messages'],
            'edit' => ['updateMessage', ['message', 'room', 'Bonjour'], 'PUT', 'v1/messages/message'],
        ];
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    #[DataProvider('calls')]
    public function test_it_calls_the_api_with_the_token_of_the_tenant(string $method, array $arguments, string $verb, string $path): void
    {
        $this->fakeWebex([$this->webexResponse(['id' => 'result'])]);

        $this->assertSame(['id' => 'result'], $this->api()->$method(...$arguments));

        $request = $this->requests[0]['request'];
        $this->assertSame($verb, $request->getMethod());
        $this->assertSame('https://webexapis.com/'.$path, (string) $request->getUri());
        $this->assertSame('Bearer webex-token', $request->getHeaderLine('Authorization'));
    }

    public function test_it_retries_after_the_delay_given_by_webex(): void
    {
        $this->fakeWebex([
            new Response(429, ['Retry-After' => '7']),
            $this->webexResponse(['id' => 'message']),
        ]);

        $this->assertSame(['id' => 'message'], $this->api()->postMessage('room', 'Bonjour'));

        $this->assertSame(['POST', 'POST'], $this->methods());
        Sleep::assertSequence([Sleep::for(7)->seconds()]);
    }

    public function test_it_waits_a_minute_when_webex_gives_no_delay(): void
    {
        $this->fakeWebex([new Response(429), $this->webexResponse([])]);

        $this->api()->getRooms();

        Sleep::assertSequence([Sleep::for(60)->seconds()]);
    }

    public function test_it_backs_off_when_webex_asks_to_retry_right_away(): void
    {
        $tooManyRequests = fn () => new Response(429, ['Retry-After' => '0']);
        $this->fakeWebex([$tooManyRequests(), $tooManyRequests(), $tooManyRequests(), $this->webexResponse([])]);

        $this->api()->getRooms();

        Sleep::assertSequence([Sleep::for(3)->seconds(), Sleep::for(6)->seconds(), Sleep::for(12)->seconds()]);
    }

    public function test_it_gives_up_after_three_retries(): void
    {
        $this->fakeWebex(array_fill(0, 5, new Response(429, ['Retry-After' => '1'])));

        try {
            $this->api()->deleteMembership('membership');
            $this->fail('The rate limit should have been reported.');
        } catch (WebexRateLimitException $exception) {
            $this->assertSame(1, $exception->getRetryAfter());
        }

        $this->assertCount(4, $this->requests);
    }

    #[DataProvider('verbs')]
    public function test_it_does_not_retry_the_other_errors(string $method): void
    {
        $this->fakeWebex([new Response(404)]);

        try {
            $this->api()->$method('v1/unknown');
            $this->fail('The error should have been reported.');
        } catch (ClientException $exception) {
            $this->assertSame(404, $exception->getCode());
        }

        $this->assertCount(1, $this->requests);
        Sleep::assertNeverSlept();
    }

    /**
     * @return array<int, array{string}>
     */
    public static function verbs(): array
    {
        return [['get'], ['post'], ['put'], ['delete']];
    }
}
