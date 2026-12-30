<?php

namespace Tests\Browser;

use App\Lib\DashboardStyle;
use App\Lib\ParticleThemes;
use App\Models\CalendarEvent;
use App\Models\Dish;
use App\Models\DishCategory;
use App\Models\FailedJob;
use App\Models\Information;
use App\Models\SuccessfulJob;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantRolesAndPermissionsService;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use Tests\Concerns\BuildsMenus;
use Tests\DuskTestCase;

class AdminTest extends DuskTestCase
{
    use BuildsMenus;

    /** A Monday. */
    private const DATE = '2026-03-02';

    private Tenant $tenant;

    private DishCategory $plats;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Lille']);
        [, $this->plats] = $this->createCategoryTree($this->tenant);
        app(TenantRolesAndPermissionsService::class)->createTenantRolesAndPermissions();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');
    }

    private function menuUrl(): string
    {
        return '/'.$this->tenant->slug.'/admin/menus/'.self::DATE;
    }

    private function field(string $name): string
    {
        return '[name="'.$name.'['.self::DATE.']"]';
    }

    /**
     * The dish rows of the category on the edited day.
     */
    private function dishRows(): string
    {
        return '.admin-dishes-input:has([name="dishes['.self::DATE.']['.$this->plats->id.'][]"])';
    }

    public function test_a_wrong_password_shows_an_error_then_the_right_one_logs_in(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit('/login')
                ->type('email', $this->admin->email)
                ->type('password', 'faux')
                ->press('Connexion')
                ->waitForText('Ces identifiants ne correspondent pas')
                ->assertInputValue('email', $this->admin->email);

            $this->signIn($browser, $this->admin)->visit('/account')->waitForText($this->admin->name);
        });
    }

    public function test_saving_the_menu_form_untouched_changes_nothing(): void
    {
        $this->createDish($this->plats, self::DATE, 'Poulet rôti', ['halal'], ['gluten']);
        Information::factory()->create([
            'tenant_id' => $this->tenant->id,
            'date' => self::DATE,
            'information' => 'Fermeture à 13h',
            'event_name' => 'Chandeleur',
            'style' => 'crepes',
        ]);

        $this->browse(function (Browser $browser) {
            $this->signIn($browser, $this->admin)
                ->visit($this->menuUrl())
                ->waitFor($this->dishRows())
                ->assertInputValue($this->field('information'), 'Fermeture à 13h')
                ->press('Sauvegarder le menu')
                ->waitForText('Menus mis à jour');
        });

        $information = Information::where('tenant_id', $this->tenant->id)->where('date', self::DATE)->sole();
        $this->assertSame(['Fermeture à 13h', 'Chandeleur', 'crepes'], [$information->information, $information->event_name, $information->style]);
        $dish = Dish::sole();
        $this->assertSame(['Poulet rôti', ['halal'], ['gluten']], [$dish->name, $dish->tags, $dish->allergens]);
    }

    public function test_dishes_are_added_and_removed_with_their_tags(): void
    {
        $this->createDish($this->plats, self::DATE, 'Poulet rôti', ['halal']);
        $this->createDish($this->plats, self::DATE, 'Saumon', ['sustainable_fishing'], ['fish']);
        $rows = $this->dishRows();

        $this->browse(function (Browser $browser) use ($rows) {
            $this->signIn($browser, $this->admin)->visit($this->menuUrl())->waitFor($rows);

            // Insert a dish between the two others
            $browser->click($rows.' > div:nth-of-type(1) > button')
                ->waitFor($rows.' > div:nth-of-type(3)')
                ->type($rows.' > div:nth-of-type(2) .admin-dishes-input-dish input', 'gratin dauphinois')
                ->keys($rows.' > div:nth-of-type(2) .admin-dishes-input-dish input', '{enter}')
                ->type($rows.' > div:nth-of-type(2) .admin-dishes-input-dish-tag input', 'Végé')
                ->keys($rows.' > div:nth-of-type(2) .admin-dishes-input-dish-tag input', '{enter}')
                ->press('Sauvegarder le menu')
                ->waitForText('Menus mis à jour')
                ->waitFor($rows.' > div:nth-of-type(3)');
        });

        $this->assertEquals([
            'Gratin dauphinois' => ['vegetarian'],
            'Poulet rôti' => ['halal'],
            'Saumon' => ['sustainable_fishing'],
        ], Dish::pluck('tags', 'name')->sortKeys()->all());

        $this->browse(function (Browser $browser) use ($rows) {
            // Emptying a row reveals its delete button
            $browser->click($rows.' > div:nth-of-type(1) .admin-dishes-input-dish .vs__clear')
                ->waitFor($rows.' > div:nth-of-type(1) > button .fa-trash-alt')
                ->click($rows.' > div:nth-of-type(1) > button')
                ->waitUntilMissing($rows.' > div:nth-of-type(3)')
                ->press('Sauvegarder le menu')
                ->waitForText('Menus mis à jour');
        });

        $this->assertEquals([
            'Gratin dauphinois' => ['vegetarian'],
            'Saumon' => ['sustainable_fishing'],
        ], Dish::pluck('tags', 'name')->sortKeys()->all());
    }

    public function test_a_style_is_picked_in_the_gallery(): void
    {
        $picker = '.style-picker:has('.$this->field('style').')';
        $search = 'input[placeholder^="Rechercher un style"]';

        $this->browse(function (Browser $browser) use ($picker, $search) {
            $this->signIn($browser, $this->admin)
                ->visit($this->menuUrl())
                ->waitFor($picker)
                // The event name suggests a style before it is saved
                ->type($this->field('event_name'), 'Soirée Halloween')
                ->waitForTextIn($picker, 'Halloween')
                ->click($picker.' button[title="Galerie des styles"]')
                ->waitForText('Choisir un style visuel')
                ->type($search, 'zzz')
                ->waitForText('Aucun style ne correspond')
                ->clear($search)
                ->type($search, 'chandeleur')
                ->waitUntilMissingText('Aucun style ne correspond')
                ->waitFor('.theme-preview')
                ->click('button:has(> .theme-preview)')
                ->waitForText('Choisir ce style')
                ->press('Choisir ce style')
                ->waitUntilMissingText('Choisir ce style')
                ->assertSelected($this->field('style'), 'crepes')
                ->press('Sauvegarder le menu')
                ->waitForText('Menus mis à jour')
                ->waitFor($picker)
                ->assertSelected($this->field('style'), 'crepes');
        });

        $this->assertSame('crepes', Information::where('date', self::DATE)->sole()->style);
    }

    public function test_an_event_is_added_to_the_themes_calendar(): void
    {
        $this->browse(function (Browser $browser) {
            $this->signIn($browser, $this->admin)
                ->visit('/'.$this->tenant->slug.'/admin/themes/2026')
                ->waitFor('select[name="style"]')
                ->type('label', 'Coupe du monde 2026')
                ->select('style', 'world_cup');
            // Typing a date depends on the browser locale
            $browser->script("document.querySelector('[name=starts_on]').value = '2026-06-11'; document.querySelector('[name=ends_on]').value = '2026-07-19';");
            $browser->press('Ajouter')->waitForText('ajouté au calendrier');
        });

        $event = CalendarEvent::sole();
        $this->assertSame(['Coupe du monde 2026', 'world_cup', '2026-06-11'], [$event->label, $event->style, $event->starts_on->format('Y-m-d')]);
    }

    public function test_the_job_monitor_unfolds_a_failed_job(): void
    {
        FailedJob::forceCreate([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\UpdateMenusFromApiJob']),
            'exception' => 'RuntimeException: API injoignable '.str_repeat('.', 100).' fin de la trace',
            'logs' => json_encode([['date' => now()->toIso8601String(), 'level' => 'error', 'message' => 'Exception lors de la récupération', 'data' => []]]),
            'failed_at' => now(),
        ]);

        $this->browse(function (Browser $browser) {
            $this->signIn($browser, $this->admin)
                ->visit('/admin/jobs')
                ->waitForText('API injoignable')
                ->assertSee('UpdateMenusFromApiJob')
                ->assertDontSee('fin de la trace')
                ->click('tr.bg-red-50 .space-y-4 > div:nth-child(2) button')
                ->waitForText('fin de la trace')
                ->assertSee('ERROR: Exception lors de la récupération');
        });
    }

    public function test_two_jobs_with_the_same_id_unfold_apart(): void
    {
        $job = ['id' => 1, 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\UpdateMenusFromApiJob', 'fin' => str_repeat('.', 100).'fin du payload'])];
        FailedJob::forceCreate([...$job, 'uuid' => (string) Str::uuid(), 'exception' => 'boom', 'failed_at' => now()]);
        SuccessfulJob::forceCreate([...$job, 'uuid' => (string) Str::uuid(), 'result' => json_encode([['date' => now()->toIso8601String(), 'level' => 'info', 'message' => 'Menus importés', 'data' => []]]), 'finished_at' => now()]);

        $this->browse(function (Browser $browser) {
            $this->signIn($browser, $this->admin)
                ->visit('/admin/jobs')
                ->waitFor('tr.bg-green-50')
                ->assertSeeIn('tr.bg-green-50', 'Menus importés')
                ->click('tr.bg-red-50 .space-y-4 > div:nth-child(1) button')
                ->waitForTextIn('tr.bg-red-50', 'fin du payload')
                ->assertDontSeeIn('tr.bg-green-50', 'fin du payload');
        });
    }

    public function test_the_form_suggests_the_same_style_as_the_dashboard(): void
    {
        $keywords = array_merge(...array_values(array_map(fn (array $theme) => $theme['keywords'] ?? [], ParticleThemes::all())));
        $expected = [];
        foreach ([...$keywords, 'Fête des Mères !', 'Déjeuner théâtre', 'Rien de spécial'] as $eventName) {
            $style = DashboardStyle::fromEventName($eventName);
            $expected[$eventName] = $style ? ParticleThemes::all()[$style]['name'] : null;
        }

        $this->browse(function (Browser $browser) use ($expected) {
            $this->signIn($browser, $this->admin)->visit($this->menuUrl())->waitFor($this->field('event_name'));

            $suggested = $browser->driver->executeAsyncScript(<<<'JS'
                const [names, field, done] = arguments;
                const input = document.querySelector(field);
                const picker = document.querySelector(field.replace('event_name', 'style')).closest('.style-picker');
                (async () => {
                    const styles = [];
                    for (const name of names) {
                        input.value = name;
                        input.dispatchEvent(new Event('input'));
                        await new Promise((resolve) => setTimeout(resolve));
                        const text = picker.lastElementChild.innerText.trim();
                        styles.push(text.endsWith("(d'après l'animation)") ? text.replace(/\s*\([^(]*$/, '') : null);
                    }
                    done(styles);
                })();
                JS, [array_map(strval(...), array_keys($expected)), $this->field('event_name')]);

            $this->assertSame($expected, array_combine(array_keys($expected), $suggested));
        });
    }

    public function test_the_suggestion_replaces_the_chosen_style_and_escape_closes_the_gallery(): void
    {
        Information::factory()->create(['tenant_id' => $this->tenant->id, 'date' => self::DATE, 'information' => null, 'event_name' => 'Halloween', 'style' => 'crepes']);
        $picker = '.style-picker:has('.$this->field('style').')';

        $this->browse(function (Browser $browser) use ($picker) {
            $this->signIn($browser, $this->admin)
                ->visit($this->menuUrl())
                ->waitForTextIn($picker, 'Suggestion : Halloween')
                ->click($picker.' button.hover\\:underline')
                ->assertSelected($this->field('style'), 'halloween')
                ->click($picker.' button[title="Galerie des styles"]')
                ->waitForText('Choisir un style visuel');
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ESCAPE);
            $browser->waitUntilMissingText('Choisir un style visuel')
                ->assertSelected($this->field('style'), 'halloween');
        });
    }
}
