<?php

namespace Tests\Feature;

use App\Enums\DashboardStyleMode;
use App\Lib\ParticleThemes;
use App\Models\CalendarEvent;
use App\Models\DishCategory;
use App\Models\Information;
use App\Models\Tenant;
use Tests\Concerns\BuildsMenus;
use Tests\TestCase;

class WebPagesTest extends TestCase
{
    use BuildsMenus;

    public function test_the_home_page_lists_active_tenants_only(): void
    {
        $active = Tenant::factory()->create(['name' => 'Lille']);
        $inactive = Tenant::factory()->inactive()->create(['name' => 'Lens']);

        $response = $this->get(route('home'));

        $response->assertOk();
        $response->assertSee('Lille');
        $response->assertDontSee('Lens');
    }

    public function test_the_legal_page_renders(): void
    {
        $this->get(route('legal'))->assertOk();
    }

    public function test_the_menu_page_renders_the_dishes_of_the_week(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        // 2026-03-02 is a Monday.
        $this->createDish($child, '2026-03-02', 'Poulet rôti', ['halal'], ['gluten', 'celery']);
        $this->createDish($child, '2026-03-02', 'Pain', [], ['gluten']);

        $response = $this->get(route('menus', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']));

        $response->assertOk();
        $response->assertSee('Poulet rôti', false);
        $response->assertSee('(Halal - <i>Allergènes : Gluten, Céleri</i>)', false);
        $response->assertSee('(<i>Allergènes : Gluten</i>)', false);
    }

    public function test_the_dashboard_renders(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti', ['halal'], ['gluten', 'celery']);

        $response = $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']));

        $response->assertOk();
        $response->assertSee('Poulet rôti', false);
        $response->assertSee('(Halal - <i class="text-3xl">Allergènes : Gluten, Céleri</i>)', false);
        $response->assertSee(config('app.name').' · ', false);
    }

    public function test_the_event_name_is_shown_without_a_title(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-02-02', 'Crêpe au sucre');
        Information::factory()->event('Chandeleur')->create(['tenant_id' => $tenant->id, 'date' => '2026-02-02']);
        $params = ['tenantSlug' => $tenant->slug, 'date' => '2026-02-02'];

        foreach (['dashboard', 'menus', 'notifications.webex'] as $routeName) {
            $response = $this->get(route($routeName, $params));

            $response->assertOk();
            $response->assertSee('Chandeleur');
            $response->assertDontSee('Événement');
        }
    }

    public function test_the_dashboard_renders_every_style(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');

        foreach (config('tsparticles.config') as $style => $options) {
            $response = $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02', 'style' => $style]));

            $this->assertContains($options['category'] ?? null, ParticleThemes::CATEGORIES, "Style {$style} has no known category");
            $this->assertLessThanOrEqual(30, $options['fpsLimit'], "Style {$style} runs too fast for the screens");
            $this->assertFalse($options['detectRetina'], "Style {$style} paints at the device pixel ratio");
            $response->assertOk();
            $response->assertSee('<div id="dashboard-particles" class="fixed inset-0 pointer-events-none">', false);
            $response->assertSee('<dashboard-particles', false);
            $response->assertSee(substr(json_encode($options['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), 1, -1), false);
        }
    }

    public function test_the_dashboard_picks_the_style_of_the_event(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Tartiflette');
        Information::factory()->event('Tartiflette')->create(['tenant_id' => $tenant->id, 'date' => '2026-03-02']);

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
            ->assertOk()
            ->assertSee('"name":"Montagne (raclette, fondue, tartiflette)"', false);
    }

    public function test_the_dashboard_picks_the_style_of_the_calendar(): void
    {
        $tenant = Tenant::factory()->create();

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-29']))
            ->assertOk()
            ->assertSee('"name":"Halloween"', false)
            ->assertSeeInOrder(['Samedi 31 octobre :', 'Halloween']);
    }

    public function test_the_dashboard_shows_burgers_on_the_burgers_and_fries_day(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-10-12', 'Burger de saumon, frites, salade');

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-12']))
            ->assertOk()
            ->assertSee('"name":"Burger"', false)
            ->assertSee('Jour des Burgers et des Frites');
    }

    public function test_admin_previews_turn_off_the_particles_watchdog(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');
        $parameters = ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02', 'style' => 'snow'];

        $this->get(route('dashboard', $parameters))->assertOk()->assertSee(":preview='false'", false);
        $this->get(route('dashboard', [...$parameters, 'preview' => 1]))->assertOk()->assertSee(":preview='true'", false);
    }

    public function test_a_burger_without_fries_shows_no_style(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-10-12', 'Burger de saumon, salade');

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-12']))
            ->assertOk()
            ->assertDontSee('<dashboard-particles', false);
    }

    public function test_the_dashboard_picks_the_style_of_an_added_event(): void
    {
        $tenant = Tenant::factory()->create();
        CalendarEvent::factory()->create(['tenant_id' => $tenant->id, 'style' => 'tennis', 'starts_on' => '2026-10-26', 'ends_on' => '2026-10-30']);

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-29']))
            ->assertOk()
            ->assertSee('"name":"Roland-Garros"', false);
    }

    public function test_the_dashboard_can_disable_the_automatic_style(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-10-29', 'Poulet rôti');
        Information::factory()->create(['tenant_id' => $tenant->id, 'date' => '2026-10-29', 'style' => 'none']);

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-29']))
            ->assertOk()
            ->assertDontSee('<dashboard-particles', false);
    }

    public function test_the_tenant_can_switch_off_every_style(): void
    {
        $tenant = Tenant::factory()->create(['dashboard_style_mode' => DashboardStyleMode::Disabled]);
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-10-29', 'Poulet rôti');
        Information::factory()->create(['tenant_id' => $tenant->id, 'date' => '2026-10-29', 'style' => 'snow']);

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-10-29']))
            ->assertOk()
            ->assertDontSee('<dashboard-particles', false);
    }

    public function test_the_dashboard_ignores_an_unknown_style(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02', 'style' => 'disco']))
            ->assertOk()
            ->assertDontSee('<dashboard-particles', false);
    }

    public function test_the_notifications_page_renders(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');

        $this->get(route('notifications', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
            ->assertOk();
    }

    public function test_the_notifications_page_points_to_the_kantine_space_before_the_bot(): void
    {
        config(['services.webex.bearer_token' => 'webex-token']);
        $tenant = Tenant::factory()->withWebex()->create();

        $this->get(route('notifications', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
            ->assertOk()
            ->assertSeeInOrder(["l'espace <b>Kantine</b> dans l'équipe Webex de votre Valley", 'au moins 10 personnes', 'bot@webex.bot'], false);
    }

    public function test_the_webex_preview_renders(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti', ['halal', 'france'], ['gluten']);

        $this->get(route('notifications.webex', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
            ->assertOk()
            ->assertSee('(Halal, Origine France - <i>Allergènes : Gluten</i>)', false);
    }

    public function test_the_menu_page_and_the_webex_message_show_the_tenant_link(): void
    {
        $tenant = Tenant::factory()->withLink('https://example.test/secret', 'Commander un plateau')->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');
        $linkUrl = route('menus.link', ['tenantSlug' => $tenant->slug]);

        foreach (['menus', 'notifications.webex'] as $routeName) {
            $this->get(route($routeName, ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
                ->assertOk()
                ->assertSee($linkUrl, false)
                ->assertSee('Commander un plateau')
                ->assertDontSee('https://example.test/secret', false);
        }
    }

    public function test_the_menu_page_shows_the_tenant_link_above_the_menus(): void
    {
        $tenant = Tenant::factory()->withLink('https://example.test/secret', 'Commander un plateau')->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');

        $this->get(route('menus', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
            ->assertOk()
            ->assertSeeInOrder(['Commander un plateau', 'Poulet rôti']);
    }

    public function test_the_menu_page_and_the_webex_message_hide_the_link_when_the_tenant_has_none(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, '2026-03-02', 'Poulet rôti');
        $linkUrl = route('menus.link', ['tenantSlug' => $tenant->slug]);

        foreach (['menus', 'notifications.webex'] as $routeName) {
            $this->get(route($routeName, ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))
                ->assertOk()
                ->assertDontSee($linkUrl, false);
        }
    }

    public function test_the_tenant_home_renders_the_menu(): void
    {
        $tenant = Tenant::factory()->create();
        $this->createCategoryTree($tenant);

        $this->get(route('tenant.home', ['tenantSlug' => $tenant->slug]))->assertOk();
    }

    public function test_the_legacy_routes_redirect_to_roubaix(): void
    {
        $this->get('/dashboard')->assertRedirect('/roubaix/dashboard');
        $this->get('/menus/2026-03-02')->assertRedirect('/roubaix/menus/2026-03-02');
        $this->get('/menu/2026-03-02')->assertRedirect('/roubaix/menus/2026-03-02');
        $this->get('/notifications')->assertRedirect('/roubaix/notifications');
    }

    public function test_the_account_page_requires_authentication(): void
    {
        $this->get(route('account'))->assertRedirect(route('login'));
    }

    public function test_the_admin_area_requires_authentication(): void
    {
        $this->get(route('admin'))->assertRedirect(route('login'));
        $this->get(route('admin.jobs'))->assertRedirect(route('login'));
    }

    public function test_the_pages_open_on_the_next_served_day(): void
    {
        // The notifications page only shows its preview when the bot is configured
        config(['services.webex.bearer_token' => 'token']);
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        // The controller reads the real clock, so stay clear of today, on a day the week view shows
        $day = now()->addWeekdays(8)->format('Y-m-d');
        $this->createDish($child, $day, 'Poulet rôti');

        foreach (['tenant.home', 'dashboard', 'notifications'] as $routeName) {
            $this->get(route($routeName, ['tenantSlug' => $tenant->slug]))->assertOk()->assertSee('Poulet rôti', false);
        }
    }

    public function test_the_dashboard_tells_how_far_the_day_is(): void
    {
        $tenant = Tenant::factory()->create();
        $dashboard = fn (string $date) => $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => $date]))->assertOk();

        $dashboard(date('Y-m-d'))->assertViewHas('diff', '');
        $dashboard(date('Y-m-d', strtotime('+3 days')))->assertViewHas('diff', 'dans 3 jours');
    }

    public function test_every_page_marks_the_burgers_and_the_fries(): void
    {
        $tenant = Tenant::factory()->create();
        [$parent, $plats] = $this->createCategoryTree($tenant);
        $sandwiches = DishCategory::factory()->childOf($parent)->create(['name' => 'Sandwich', 'type' => 'mains', 'meta' => ['ignore_special_day' => true]]);
        $this->createDish($plats, '2026-03-02', 'Le burger de poulet halal au Maroilles, frites');
        $this->createDish($plats, '2026-03-02', 'Carbonnade flamande, frites');
        $this->createDish($plats, '2026-03-02', 'Saumon');
        $this->createDish($sandwiches, '2026-03-03', 'Le bagnat : Pain burger sésame, thon');

        // What stands between the dash of the list and the name of the dish
        $icons = function (string $routeName, string $date, string $dish) use ($tenant): string {
            $content = $this->get(route($routeName, ['tenantSlug' => $tenant->slug, 'date' => $date]))->assertOk()->getContent();
            $this->assertSame(1, preg_match('/-\s+((?:(?:<i class="[^"]*"><\/i>|🍔|🍟)\s*)*)'.$dish.'/u', $content, $matches), $routeName.' '.$dish);

            return str_replace(['<i class="fa-solid fa-burger-cheese"></i>', '<i class="fa-solid fa-french-fries"></i>', ' ', "\n"], ['🍔', '🍟', '', ''], $matches[1]);
        };

        foreach (['menus', 'dashboard', 'notifications.webex'] as $routeName) {
            $this->assertSame('🍔🍟', $icons($routeName, '2026-03-02', 'Le burger de poulet'), $routeName);
            $this->assertSame('🍟', $icons($routeName, '2026-03-02', 'Carbonnade'), $routeName);
            $this->assertSame('', $icons($routeName, '2026-03-02', 'Saumon'), $routeName);
        }
        // A sandwich alone in its category has no list on the dashboard
        foreach (['menus', 'notifications.webex'] as $routeName) {
            $this->assertSame('', $icons($routeName, '2026-03-03', 'Le bagnat'), $routeName);
        }
    }

    public function test_the_only_burger_of_a_category_is_marked_on_the_dashboard(): void
    {
        $tenant = Tenant::factory()->create();
        [, $plats] = $this->createCategoryTree($tenant, 'mains', 'Plats', 'Plats');
        $this->createDish($plats, '2026-03-02', 'Fish burger');

        $content = $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/fa-burger-cheese"><\/i>\s*Fish burger/', $content);
    }

    public function test_a_day_without_dishes_says_so_and_keeps_its_information(): void
    {
        $tenant = Tenant::factory()->create();
        [, $plats] = $this->createCategoryTree($tenant);
        $this->createDish($plats, '2026-03-02', 'Saumon');
        Information::factory()->create(['tenant_id' => $tenant->id, 'date' => '2026-03-03', 'information' => 'Cantine fermée']);

        $week = $this->get(route('menus', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))->assertOk()->assertSee('Cantine fermée');
        $this->assertSame(4, substr_count($week->getContent(), 'Aucun menu pour ce jour'));

        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-03']))->assertOk()->assertSee('Aucun menu pour ce jour');
        $this->get(route('dashboard', ['tenantSlug' => $tenant->slug, 'date' => '2026-03-02']))->assertOk()->assertDontSee('Aucun menu pour ce jour');
    }

    public function test_the_webex_preview_falls_back_to_the_next_served_day(): void
    {
        $tenant = Tenant::factory()->create();
        [, $child] = $this->createCategoryTree($tenant);
        $this->createDish($child, now()->addWeekdays(8)->format('Y-m-d'), 'Poulet rôti');

        $this->get(route('notifications.webex', ['tenantSlug' => $tenant->slug, 'date' => 'bientot']))->assertOk()->assertSee('Poulet rôti', false);
    }
}
