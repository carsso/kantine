<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function cronOf(string $command): array
    {
        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_ends_with((string) $event->command, ' '.$command))
            ->map(fn (Event $event) => $event->expression)
            ->values()
            ->all();
    }

    public function test_the_menu_is_sent_to_webex_every_weekday_morning(): void
    {
        $this->assertSame(['30 9 * * 1-5'], $this->cronOf('kantine:notify-webex'));
    }

    public function test_the_dashboards_are_refreshed_at_night_and_after_lunch(): void
    {
        $this->assertEqualsCanonicalizing(['30 0 * * *', '30 15 * * *'], $this->cronOf('kantine:refresh-dashboard'));
    }

    public function test_the_menus_are_imported_every_ten_minutes(): void
    {
        $this->assertSame(['*/10 * * * *'], $this->cronOf('kantine:update-menus-from-api'));
    }
}
