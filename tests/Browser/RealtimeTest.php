<?php

namespace Tests\Browser;

use App\Events\DashboardRefreshEvent;
use App\Events\MenuUpdatedEvent;
use App\Models\DishCategory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DayService;
use App\Services\TenantRolesAndPermissionsService;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsMenus;
use Tests\DuskTestCase;

class RealtimeTest extends DuskTestCase
{
    use BuildsMenus;

    private const DATE = '2026-03-02';

    private Tenant $tenant;

    private DishCategory $plats;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Lille']);
        [, $this->plats] = $this->createCategoryTree($this->tenant);
        $this->createDish($this->plats, self::DATE, 'Poulet rôti');
    }

    /**
     * Opens a page and marks it: a reload loses the mark.
     */
    private function openAndMark(Browser $browser, string $page): Browser
    {
        $browser->visit('/'.$this->tenant->slug.'/'.$page.'/'.self::DATE)
            ->waitForText('Poulet rôti')
            ->waitFor('.echo-state[title="État du websocket : connected"]')
            ->waitUntil("window.Echo.connector.pusher.channel('public').subscribed");
        $browser->script('window.sameDocument = true');

        return $browser;
    }

    public function test_the_public_pages_follow_the_menu_saved_by_an_admin(): void
    {
        app(TenantRolesAndPermissionsService::class)->createTenantRolesAndPermissions();
        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');
        $dish = '.admin-dishes-input:has([name="dishes['.self::DATE.']['.$this->plats->id.'][]"]) .admin-dishes-input-dish input';

        $this->browse(function (Browser $dashboard, Browser $menus, Browser $form) use ($admin, $dish) {
            $this->openAndMark($dashboard, 'dashboard');
            $this->openAndMark($menus, 'menus');

            $this->signIn($form, $admin)
                ->visit('/'.$this->tenant->slug.'/admin/menus/'.self::DATE)
                ->waitFor($dish)
                ->type($dish, 'Saumon grillé')
                ->keys($dish, '{enter}')
                ->press('Sauvegarder le menu')
                ->waitForText('Menus mis à jour');

            foreach ([$dashboard, $menus] as $page) {
                $page->waitForText('Saumon grillé')->assertDontSee('Poulet rôti')->assertScript('window.sameDocument === undefined');
            }
        });
    }

    public function test_the_dashboard_ignores_the_menu_of_another_day(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openAndMark($browser, 'dashboard');
            $browser->script("window.Echo.channel('public').listen('MenuUpdatedEvent', (e) => { window.receivedDate = e.menu.date; })");

            MenuUpdatedEvent::dispatch(app(DayService::class)->getDay($this->tenant, '2026-03-03'));

            // Long enough for a reload to start
            $browser->waitUntil("window.receivedDate === '2026-03-03'")
                ->pause(500)
                ->assertScript('window.sameDocument === true');
        });
    }

    public function test_the_dashboard_reloads_on_demand(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openAndMark($browser, 'dashboard');

            DashboardRefreshEvent::dispatch();

            $browser->waitUntil('window.sameDocument === undefined')->waitForText('Poulet rôti');
        });
    }
}
