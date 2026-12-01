<?php

namespace Tests\Feature;

use App\Jobs\ProcessWebexMenuNotification;
use App\Libraries\WebexApi;
use App\Libraries\WebexApiClient;
use App\Models\Tenant;
use App\Services\DayService;
use Carbon\CarbonInterface;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Sleep;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\BuildsMenus;
use Tests\TestCase;

class ProcessWebexMenuNotificationTest extends TestCase
{
    use BuildsMenus;

    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $requests = [];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->travelTo('2026-03-02 09:30:00');
        $this->tenant = Tenant::factory()->withWebex()->create();
        [, $child] = $this->createCategoryTree($this->tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');
    }

    public function test_it_posts_the_menu_when_the_room_has_none(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => []]),
            $this->webexResponse(['id' => 'menu-message']),
        ]);

        $this->runJob(notifyUpdate: false);

        $this->assertSame(['GET', 'POST'], $this->methods());
        $this->assertStringContainsString('Poulet rôti', $this->body(1)['html']);
    }

    public function test_an_update_replies_under_an_old_menu_message(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => [$this->menuMessage(now()->subHour())]]),
            $this->webexResponse(['id' => 'menu-message']),
            $this->webexResponse(['id' => 'reply']),
        ]);

        $this->runJob(notifyUpdate: true);

        $this->assertSame(['GET', 'PUT', 'POST'], $this->methods());
        $this->assertStringContainsString('Menu mis à jour à', $this->body(2)['html']);
        $this->assertSame('menu-message', $this->body(2)['parentId']);
    }

    public function test_an_update_edits_a_freshly_posted_menu_without_replying(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => [$this->menuMessage(now()->subMinute())]]),
            $this->webexResponse(['id' => 'menu-message']),
        ]);

        $this->runJob(notifyUpdate: true);

        $this->assertSame(['GET', 'PUT'], $this->methods());
        $this->assertStringContainsString('Poulet rôti', $this->body(1)['html']);
    }

    private function runJob(bool $notifyUpdate): void
    {
        $menu = app(DayService::class)->getDay($this->tenant, '2026-03-02');
        $room = ['id' => 'room', 'title' => 'Équipe', 'isReadOnly' => false];

        (new ProcessWebexMenuNotification($this->tenant, $room, $menu, '2026-03-02', $notifyUpdate, 'API Restauration (API)'))
            ->handleLoggedJob();
    }

    /**
     * @return array<string, mixed>
     */
    private function menuMessage(CarbonInterface $createdAt): array
    {
        return [
            'id' => 'menu-message',
            'personEmail' => 'bot@webex.bot',
            'text' => 'Menu du lundi 2 mars 2026 '.route('menus', ['tenantSlug' => $this->tenant->slug, 'date' => '2026-03-02']),
            'created' => $createdAt->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /**
     * @param  array<int, Response>  $responses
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
