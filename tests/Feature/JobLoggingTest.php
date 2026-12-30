<?php

namespace Tests\Feature;

use App\Events\MenuUpdatedEvent;
use App\Jobs\UpdateMenusFromApiJob;
use App\Models\DishCategory;
use App\Models\FailedJob;
use App\Models\Job;
use App\Models\SuccessfulJob;
use App\Models\Tenant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsMenus;
use Tests\TestCase;

/**
 * Runs a job through a real database queue, as the worker does in production.
 */
class JobLoggingTest extends TestCase
{
    use BuildsMenus;

    private const API_URL = 'https://api.example.test/menus';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['meta' => [
            'api_type' => 'api-restauration',
            'api_url' => self::API_URL,
            'api_category_mapping' => ['Grill' => 'pole-chaud'],
        ]]);
        $this->createCategoryTree($this->tenant);
        DishCategory::factory()
            ->childOf(DishCategory::where('name_slug', 'pole-chaud')->first())
            ->create(['name' => 'Garnitures', 'type' => 'mains']);
    }

    private function fakeApiDish(): void
    {
        Http::fake([self::API_URL => Http::response([[
            'periode' => 'midi',
            'rupture' => 'FALSE',
            'feuille' => 'Grill',
            'date' => now()->addDay()->format('d/m/Y'),
            'dateUs' => now()->addDay()->format('Ymd'),
            'nom' => 'Poulet rôti',
            'info1' => '',
            'info2' => '',
            'accompagnement' => 'FALSE',
            'vegetarien' => 'FALSE',
            'bio' => 'FALSE',
            'local' => 'FALSE',
            'saison' => 'FALSE',
            'equitable' => 'FALSE',
            'peche' => 'FALSE',
            'france' => 'FALSE',
        ]])]);
    }

    private function runThroughTheQueue(): void
    {
        UpdateMenusFromApiJob::dispatch($this->tenant)->onConnection('database');
        $this->assertSame(1, Job::count());

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        $this->assertSame(0, Job::count());
    }

    public function test_a_job_that_changed_something_is_recorded_as_successful(): void
    {
        $this->fakeApiDish();

        $this->runThroughTheQueue();

        $this->assertDatabaseHas('dishes', ['name' => 'Poulet rôti', 'tenant_id' => $this->tenant->id]);
        $job = SuccessfulJob::sole();
        $this->assertSame('database', $job->connection);
        $this->assertSame(UpdateMenusFromApiJob::class, $job->payload['displayName']);
        $this->assertContains('Menus updated successfully', array_column($job->result, 'message'));
        $this->assertSame(0, FailedJob::count());
    }

    public function test_a_job_with_nothing_to_do_leaves_no_trace(): void
    {
        Http::fake([self::API_URL => Http::response([])]);

        $this->runThroughTheQueue();

        $this->assertSame(0, SuccessfulJob::count());
        $this->assertSame(0, FailedJob::count());
    }

    public function test_a_failing_job_is_recorded_once_with_its_error(): void
    {
        Http::fake([self::API_URL => Http::response('boom', 500)]);

        $this->runThroughTheQueue();

        $job = FailedJob::sole();
        $this->assertStringContainsString('Erreur lors de la récupération du menu', $job->exception);
        $this->assertSame('error', collect($job->logs)->last()['level']);
        $this->assertSame(0, SuccessfulJob::count());
    }

    public function test_a_broadcast_failure_does_not_fail_the_job(): void
    {
        Event::listen(MenuUpdatedEvent::class, fn () => throw new \RuntimeException('Reverb injoignable'));
        $this->fakeApiDish();

        $this->runThroughTheQueue();

        $this->assertDatabaseHas('dishes', ['name' => 'Poulet rôti']);
        $this->assertSame(0, FailedJob::count());
        $this->assertContains('Erreur lors de la mise à jour du menu', array_column(SuccessfulJob::sole()->result, 'message'));
    }
}
