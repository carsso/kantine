<?php

namespace Tests\Browser;

use App\Models\Tenant;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsMenus;
use Tests\DuskTestCase;

class PublicPagesTest extends DuskTestCase
{
    use BuildsMenus;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Lille']);
        [, $plats] = $this->createCategoryTree($this->tenant);
        // Always on the next served week, whatever the time the server sees
        $this->createDish($plats, now()->addWeekdays(2)->format('Y-m-d'), 'Poulet rôti', ['halal'], ['gluten']);
    }

    public function test_a_visitor_goes_from_the_home_page_to_the_menus(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/')
                ->waitForText('Bienvenue sur')
                ->click('main a[href$="/'.$this->tenant->slug.'"]')
                ->waitForText('Menus de la semaine')
                ->assertSee('Poulet rôti')
                ->assertSee('Halal')
                ->clickLink('Semaine suivante')
                ->waitUntilMissingText('Poulet rôti')
                ->assertSee('Aucun menu pour ce jour')
                ->clickLink('Semaine précédente')
                ->waitForText('Poulet rôti');
        });
    }

    public function test_the_mobile_menu_opens_and_navigates(): void
    {
        $link = '[id^="headlessui-disclosure-panel"] a[href$="/notifications"]';

        $this->browse(function (Browser $browser) use ($link) {
            $browser->resize(390, 844)
                ->visit('/'.$this->tenant->slug)
                ->waitFor('nav button')
                ->assertMissing($link)
                ->click('nav button')
                ->waitFor($link)
                ->click($link)
                ->waitForLocation('/'.$this->tenant->slug.'/notifications');
        });
    }

    public function test_the_dashboard_draws_its_particles(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/'.$this->tenant->slug.'/dashboard?style=halloween&preview=1')
                ->waitForText('Poulet rôti')
                ->waitFor('canvas');

            // The canvas starts blank: wait until something is painted on it
            $browser->waitUntil(<<<'JS'
                (() => {
                    const canvas = document.querySelector('canvas');
                    const copy = document.createElement('canvas');
                    copy.width = canvas.width;
                    copy.height = canvas.height;
                    if (!copy.width || !copy.height) return false;
                    const context = copy.getContext('2d');
                    context.drawImage(canvas, 0, 0);
                    return context.getImageData(0, 0, copy.width, copy.height).data.some((value) => value > 0);
                })()
                JS, 15);
        });
    }

    public function test_the_dashboard_without_a_style_has_no_particles(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/'.$this->tenant->slug.'/dashboard?style=none')
                ->waitForText('Poulet rôti')
                ->assertMissing('canvas');
        });
    }
}
