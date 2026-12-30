<?php

namespace Tests\Feature;

use App\Jobs\ProcessWebexMenuNotification;
use App\Models\Tenant;
use App\Services\WebexNotificationService;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsMenus;
use Tests\Concerns\FakesWebex;
use Tests\TestCase;

class WebexNotificationServiceTest extends TestCase
{
    use BuildsMenus;
    use FakesWebex;

    private const DATE = '2026-03-02';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function tenantWithMenu(): Tenant
    {
        $tenant = Tenant::factory()->withWebex()->create(['name' => 'Lille']);
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, self::DATE, 'Poulet rôti');

        return $tenant;
    }

    public function test_it_queues_one_notification_per_room(): void
    {
        $tenant = $this->tenantWithMenu();
        $this->fakeWebex([$this->webexResponse(['items' => [
            ['id' => 'first', 'title' => 'Première', 'isReadOnly' => false],
            ['id' => 'second', 'title' => 'Seconde', 'isReadOnly' => false],
        ]])]);

        $result = app(WebexNotificationService::class)->sendMenuNotifications($tenant, self::DATE, true, 'Germain');

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['notifications_sent']);
        Queue::assertPushed(ProcessWebexMenuNotification::class, 2);
        Queue::assertPushed(fn (ProcessWebexMenuNotification $job) => $job->room['id'] === 'second'
            && $job->tenant->is($tenant)
            && $job->date === self::DATE
            && $job->notifyUpdate === true
            && $job->initiator === 'Germain');
    }

    public function test_it_sends_nothing_without_a_token(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Lille']);

        $result = app(WebexNotificationService::class)->sendMenuNotifications($tenant, self::DATE);

        $this->assertFalse($result['success']);
        $this->assertSame('Webex bearer token not set for tenant Lille', $result['message']);
        Queue::assertNothingPushed();
    }

    public function test_it_sends_nothing_on_a_day_without_dishes(): void
    {
        $this->fakeWebex([]);

        $result = app(WebexNotificationService::class)->sendMenuNotifications($this->tenantWithMenu(), '2026-03-03');

        $this->assertFalse($result['success']);
        $this->assertSame('No dishes for date 2026-03-03 for tenant Lille', $result['message']);
        $this->assertSame([], $this->requests);
        Queue::assertNothingPushed();
    }
}
