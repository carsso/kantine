<?php

namespace Tests\Feature;

use App\Jobs\ProcessWebexMenuNotification;
use App\Models\SuccessfulJob;
use App\Models\Tenant;
use App\Services\DayService;
use Carbon\CarbonInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Sleep;
use Tests\Concerns\BuildsMenus;
use Tests\Concerns\FakesWebex;
use Tests\TestCase;

class ProcessWebexMenuNotificationTest extends TestCase
{
    use BuildsMenus;
    use FakesWebex;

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

    public function test_it_skips_a_read_only_room(): void
    {
        $this->fakeWebex([]);

        $this->runJob(notifyUpdate: false, room: ['isReadOnly' => true]);

        $this->assertSame([], $this->requests);
    }

    public function test_it_skips_a_tenant_without_a_webex_token(): void
    {
        $this->tenant->update(['webex_bearer_token' => null]);
        $this->fakeWebex([]);

        $this->runJob(notifyUpdate: false);

        $this->assertSame([], $this->requests);
    }

    public function test_it_ignores_the_messages_of_other_people(): void
    {
        $message = [...$this->menuMessage(now()->subHour()), 'personEmail' => 'someone@example.test'];
        $this->fakeWebex([
            $this->webexResponse(['items' => [$message]]),
            $this->webexResponse(['id' => 'menu-message']),
        ]);

        $this->runJob(notifyUpdate: false);

        $this->assertSame(['GET', 'POST'], $this->methods());
    }

    public function test_it_edits_silently_when_no_update_reply_is_requested(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => [$this->menuMessage(now()->subHour())]]),
            $this->webexResponse(['id' => 'menu-message']),
        ]);

        $this->runJob(notifyUpdate: false);

        $this->assertSame(['GET', 'PUT'], $this->methods());
    }

    public function test_it_posts_a_new_message_when_the_old_one_was_edited_too_often(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => [$this->menuMessage(now()->subHour())]]),
            new Response(400, [], json_encode(['message' => 'Max allowed number of edits per activity reached'])),
            $this->webexResponse(['id' => 'new-menu-message']),
        ]);

        $this->runJob(notifyUpdate: true);

        $this->assertSame(['GET', 'PUT', 'POST'], $this->methods());
        $this->assertStringContainsString('Poulet rôti', $this->body(2)['html']);
        $this->assertNull($this->body(2)['parentId']);
    }

    public function test_it_fails_when_the_message_cannot_be_edited(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => [$this->menuMessage(now()->subHour())]]),
            new Response(403, [], json_encode(['message' => 'Forbidden'])),
        ]);

        $this->expectException(ClientException::class);
        $this->runJob(notifyUpdate: false);
    }

    public function test_it_is_unique_per_tenant_and_room(): void
    {
        $job = new ProcessWebexMenuNotification($this->tenant, ['id' => 'room'], [], '2026-03-02');

        $this->assertSame($this->tenant->id.' - room', $job->uniqueId());
    }

    /**
     * @param  array<string, mixed>  $room
     */
    private function runJob(bool $notifyUpdate, array $room = []): void
    {
        $menu = app(DayService::class)->getDay($this->tenant, '2026-03-02');
        $room = [...['id' => 'room', 'title' => 'Équipe', 'isReadOnly' => false], ...$room];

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

    public function test_it_skips_a_day_without_a_menu(): void
    {
        $this->fakeWebex([]);

        $job = new ProcessWebexMenuNotification($this->tenant, ['id' => 'room', 'title' => 'Cantine', 'isReadOnly' => false], [], '2026-03-02');
        $job->handleLoggedJob();

        $this->assertSame([], $this->requests);
        $this->assertSame('No menu for date 2026-03-02, skipping', $job->jobLogs[0]['message']);
    }

    public function test_it_runs_through_the_queue_and_is_recorded(): void
    {
        $this->fakeWebex([
            $this->webexResponse(['items' => []]),
            $this->webexResponse(['id' => 'menu-message']),
        ]);
        $menu = app(DayService::class)->getDay($this->tenant, '2026-03-02');

        ProcessWebexMenuNotification::dispatch($this->tenant, ['id' => 'room', 'title' => 'Cantine', 'isReadOnly' => false], $menu, '2026-03-02')->onConnection('database');
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame(['GET', 'POST'], $this->methods());
        $this->assertSame(ProcessWebexMenuNotification::class, SuccessfulJob::sole()->payload['displayName']);
    }
}
