<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** همه‌ی کارهای زمان‌بندی‌شده ثبت شده‌اند، همپوشانی ندارند و زمان‌های روزانه‌شان یکی نیست */
class ScheduleTest extends TestCase
{
    /** @var array<string, string> فرمان ← عبارت cron مورد انتظار */
    private const EXPECTED = [
        'ava:publish-scheduled' => '* * * * *',
        'ava:fetch-prices' => '* * * * *',
        'ava:ai-pipeline' => '* * * * *',
        'ava:fetch-rss' => '*/5 * * * *',
        'ava:send-daily-digest' => '0 * * * *',
        'ava:backup --type=full' => '* * * * *',
        'ava:backup --type=db' => '* * * * *',
        'ava:backup --type=diff' => '* * * * *',
        'ava:backup-clean' => '0 4 * * *',
        'ava:prune-page-visits' => '30 3 * * *',
        'ava:prune-drafts' => '45 3 * * *',
    ];

    /** @return array<string, Event> */
    private function events(): array
    {
        $events = [];
        foreach (app(Schedule::class)->events() as $event) {
            foreach (array_keys(self::EXPECTED) as $command) {
                if (str_contains((string) $event->command, $command)) {
                    $events[$command] = $event;
                }
            }
        }

        return $events;
    }

    public function test_every_job_is_registered_with_the_expected_time_and_without_overlapping(): void
    {
        $events = $this->events();

        foreach (self::EXPECTED as $command => $expression) {
            $this->assertArrayHasKey($command, $events, "{$command} زمان‌بندی نشده است");
            $this->assertSame($expression, $events[$command]->expression, $command);
            $this->assertTrue($events[$command]->withoutOverlapping, "{$command} باید withoutOverlapping باشد");
        }
    }

    public function test_no_unexpected_scheduled_command_exists_and_daily_jobs_never_share_a_minute(): void
    {
        $all = app(Schedule::class)->events();
        $this->assertCount(count(self::EXPECTED), array_filter($all, fn (Event $event): bool => $event->command !== null && $event->command !== ''), 'کار زمان‌بندی‌شده‌ی ثبت‌نشده در فهرست و docs/deploy-notes.md');

        $daily = array_filter(self::EXPECTED, fn (string $expression): bool => ! str_starts_with($expression, '*'));
        $this->assertSame(count($daily), count(array_unique($daily)));
    }

    public function test_every_scheduled_command_exists_in_artisan(): void
    {
        $registered = array_keys(Artisan::all());

        foreach (array_keys(self::EXPECTED) as $command) {
            // کلید می‌تواند گزینه هم داشته باشد (ava:backup --type=db)؛ نام فرمان همان کلمه‌ی اول است
            $this->assertContains(explode(' ', $command)[0], $registered, $command);
        }
    }
}
