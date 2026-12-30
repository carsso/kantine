<?php

namespace Tests\Feature;

use App\Jobs\ProcessWebexMenuNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantRolesAndPermissionsService;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsMenus;
use Tests\Concerns\FakesWebex;
use Tests\TestCase;

class AdminWebexTest extends TestCase
{
    use BuildsMenus;
    use FakesWebex;

    private function actingAsAdminOf(Tenant $tenant): void
    {
        app(TenantRolesAndPermissionsService::class)->createTenantRolesAndPermissions();
        $user = User::factory()->create();
        $user->assignRole('Tenant Admin '.$tenant->slug);
        $this->actingAs($user);
    }

    public function test_the_page_shows_the_rooms_and_the_messages_of_the_bot(): void
    {
        $tenant = Tenant::factory()->withWebex()->create();
        $this->actingAsAdminOf($tenant);
        $this->fakeWebex([
            $this->webexResponse(['items' => [['id' => 'room', 'title' => 'Équipe', 'creatorId' => 'person-1']]]),
            $this->webexResponse(['items' => [
                ['personId' => 'person-1', 'personDisplayName' => 'Camille', 'personEmail' => 'camille@example.test', 'isModerator' => true],
            ]]),
            $this->webexResponse(['items' => [
                ['id' => 'menu', 'personEmail' => 'bot@webex.bot', 'html' => '<b>Menu du jour</b>', 'created' => '2026-03-02T08:30:00.000Z'],
                ['id' => 'answer', 'personEmail' => 'camille@example.test', 'html' => 'Merci le bot', 'created' => '2026-03-02T08:31:00.000Z'],
            ]]),
        ]);

        $this->get(route('admin.webex', ['tenantSlug' => $tenant->slug]))
            ->assertOk()
            ->assertSee('Équipe')
            ->assertSeeInOrder(['Camille', '(modérateur)', '(créateur)'])
            ->assertSee('02/03/2026 09:30')
            ->assertSee('<b>Menu du jour</b>', false)
            ->assertDontSee('Merci le bot');
    }

    public function test_the_page_is_forbidden_without_a_token(): void
    {
        $tenant = Tenant::factory()->create();
        $this->actingAsAdminOf($tenant);

        $this->get(route('admin.webex', ['tenantSlug' => $tenant->slug]))->assertForbidden();
    }

    public function test_an_admin_can_send_the_menu_of_the_day(): void
    {
        Queue::fake();
        $tenant = Tenant::factory()->withWebex()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, date('Y-m-d'), 'Poulet rôti');
        $this->actingAsAdminOf($tenant);
        $this->fakeWebex([$this->webexResponse(['items' => [['id' => 'room', 'title' => 'Équipe', 'isReadOnly' => false]]])]);

        $this->post(route('admin.webex.notify', ['tenantSlug' => $tenant->slug]))
            ->assertRedirect(route('admin.jobs'))
            ->assertSessionHas('flash_success', 'Notifications Webex envoyées avec succès');

        Queue::assertPushed(fn (ProcessWebexMenuNotification $job) => $job->notifyUpdate === true);
    }

    public function test_the_admin_is_told_when_there_is_no_menu_to_send(): void
    {
        Queue::fake();
        $tenant = Tenant::factory()->withWebex()->create(['name' => 'Lille']);
        $this->actingAsAdminOf($tenant);

        $this->post(route('admin.webex.notify', ['tenantSlug' => $tenant->slug]))
            ->assertRedirect(route('admin.webex', ['tenantSlug' => $tenant->slug]))
            ->assertSessionHas('flash_error', 'No dishes for date '.date('Y-m-d').' for tenant Lille');

        Queue::assertNothingPushed();
    }
}
