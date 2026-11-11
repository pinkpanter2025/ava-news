<?php

namespace Tests\Feature\Backup;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\OffsiteCopier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** زمان‌بندی پشتیبان‌گیری از پنل: همه‌ی حالت‌های تکرار، نگهداری، کپی بیرونی، هشدار و دسترسی */
class BackupScheduleTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private BackupSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->schedule = app(BackupSchedule::class);
    }

    private function at(string $dateTime): CarbonImmutable
    {
        return CarbonImmutable::parse($dateTime, 'Asia/Tehran');
    }

    /** مجموعه‌ی پشتیبان ساختگی روی دیسک تستی */
    private function putBackup(string $type, string $stamp): string
    {
        $name = "ava-news-{$type}-{$stamp}";
        $disk = Storage::disk(BackupCatalog::DISK);
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.zip", 'zip');
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.manifest.json", '{}');
        $disk->put(BackupCatalog::DIRECTORY."/{$name}.meta.json", json_encode(['name' => $name, 'type' => $type, 'created_at' => CarbonImmutable::createFromFormat('Y-m-d-H-i-s', $stamp, 'Asia/Tehran')->toIso8601String(), 'parts' => ["{$name}.zip"], 'counts' => []]));

        return $name;
    }

    // ---- پیش‌فرض و اعتبارسنجی ----

    public function test_defaults_come_from_config_until_panel_saves(): void
    {
        $all = $this->schedule->all();

        $this->assertTrue($all['full']['enabled']);
        $this->assertSame('weekly', $all['full']['frequency']);
        $this->assertSame([5], $all['full']['weekdays']);
        $this->assertSame('02:30', $all['full']['time']);
        $this->assertSame(4, $all['full']['keep_count']);
        $this->assertSame('daily', $all['db']['frequency']);
        $this->assertSame('03:00', $all['db']['time']);
        $this->assertSame(7, $all['db']['keep_count']);
        $this->assertFalse($all['destinations']['s3']['enabled']);
        $this->assertSame('simple', $all['mode']);
    }

    public function test_saved_values_are_stored_in_settings_table_and_override_config(): void
    {
        $this->schedule->save(['full' => ['enabled' => true, 'frequency' => 'monthly', 'day_of_month' => 15, 'time' => '05:10:00', 'keep_mode' => 'days', 'keep_days' => 90]]);

        $this->assertDatabaseHas('settings', ['key' => BackupSchedule::KEY]);
        $full = app(BackupSchedule::class)->job('full');
        $this->assertSame('monthly', $full['frequency']);
        $this->assertSame(15, $full['day_of_month']);
        $this->assertSame('05:10', $full['time']);
        $this->assertSame('days', $full['keep_mode']);
        $this->assertSame(90, $full['keep_days']);
    }

    public function test_invalid_input_is_corrected_not_stored(): void
    {
        $saved = $this->schedule->save([
            'full' => ['frequency' => 'hourly', 'time' => '25:99', 'weekdays' => [9, 'x'], 'day_of_month' => 99, 'keep_mode' => 'forever', 'keep_count' => 0, 'keep_days' => 99999],
            'destinations' => ['s3' => ['path' => '../etc', 'enabled' => true]],
        ]);

        $this->assertSame('weekly', $saved['full']['frequency']);
        $this->assertSame('02:30', $saved['full']['time']);
        $this->assertSame([5], $saved['full']['weekdays']);
        $this->assertSame(31, $saved['full']['day_of_month']);
        $this->assertSame('count', $saved['full']['keep_mode']);
        $this->assertSame(1, $saved['full']['keep_count']);
        $this->assertSame(3650, $saved['full']['keep_days']);
        $this->assertSame('ava-news', $saved['destinations']['s3']['path']);
    }

    // ---- نوبت اجرا ----

    public function test_daily_is_due_only_at_its_time(): void
    {
        $this->schedule->save(['db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '04:15']]);

        $this->assertTrue($this->schedule->isDue('db', $this->at('2026-11-11 04:15:30')));
        $this->assertFalse($this->schedule->isDue('db', $this->at('2026-11-11 04:16:00')));
        $this->assertFalse($this->schedule->isDue('db', $this->at('2026-11-11 03:15:00')));
    }

    public function test_weekly_runs_only_on_selected_weekdays(): void
    {
        // شنبه (۶) و سه‌شنبه (۲)؛ ۲۰۲۶-۱۱-۱۴ شنبه است
        $this->schedule->save(['full' => ['enabled' => true, 'frequency' => 'weekly', 'weekdays' => [6, 2], 'time' => '01:00']]);

        $this->assertTrue($this->schedule->isDue('full', $this->at('2026-11-14 01:00')));
        $this->assertTrue($this->schedule->isDue('full', $this->at('2026-11-17 01:00')));
        $this->assertFalse($this->schedule->isDue('full', $this->at('2026-11-15 01:00')));
        $this->assertFalse($this->schedule->isDue('full', $this->at('2026-11-13 01:00')));
    }

    public function test_monthly_runs_on_the_chosen_day_and_falls_back_to_last_day_of_short_months(): void
    {
        $this->schedule->save(['full' => ['enabled' => true, 'frequency' => 'monthly', 'day_of_month' => 31, 'time' => '02:00']]);

        $this->assertTrue($this->schedule->isDue('full', $this->at('2026-12-31 02:00')));
        $this->assertTrue($this->schedule->isDue('full', $this->at('2026-02-28 02:00')));
        $this->assertFalse($this->schedule->isDue('full', $this->at('2026-02-27 02:00')));
        $this->assertTrue($this->schedule->isDue('full', $this->at('2026-04-30 02:00')));
    }

    public function test_disabled_type_is_never_due_and_has_no_next_run(): void
    {
        $this->schedule->save(['db' => ['enabled' => false, 'time' => '03:00']]);

        $this->assertFalse($this->schedule->isDue('db', $this->at('2026-11-11 03:00')));
        $this->assertNull($this->schedule->nextRun('db', $this->at('2026-11-11 00:00')));
        $this->assertNull($this->schedule->previousRun('db', $this->at('2026-11-11 12:00')));
        $this->assertFalse($this->schedule->isOverdue('db', $this->at('2026-11-12 12:00')));
    }

    public function test_next_and_previous_run_for_every_frequency(): void
    {
        $this->schedule->save([
            'db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00'],
            'full' => ['enabled' => true, 'frequency' => 'weekly', 'weekdays' => [5], 'time' => '02:30'],
        ]);
        $now = $this->at('2026-11-11 10:00'); // چهارشنبه

        $this->assertEquals($this->at('2026-11-12 03:00'), $this->schedule->nextRun('db', $now));
        $this->assertEquals($this->at('2026-11-11 03:00'), $this->schedule->previousRun('db', $now));
        $this->assertEquals($this->at('2026-11-13 02:30'), $this->schedule->nextRun('full', $now));
        $this->assertEquals($this->at('2026-11-06 02:30'), $this->schedule->previousRun('full', $now));

        $this->schedule->save(['full' => ['enabled' => true, 'frequency' => 'monthly', 'day_of_month' => 1, 'time' => '02:30']]);
        $this->assertEquals($this->at('2026-12-01 02:30'), $this->schedule->nextRun('full', $now));
        $this->assertEquals($this->at('2026-11-01 02:30'), $this->schedule->previousRun('full', $now));
    }

    public function test_laravel_scheduler_reads_the_database_not_env(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => str_contains((string) $e->command, 'ava:backup --type=db'));
        $this->assertNotNull($event);

        $this->schedule->save(['db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '06:07']]);
        $this->travelTo($this->at('2026-11-11 06:07:10'));
        $this->assertTrue($event->filtersPass($this->app));

        $this->schedule->save(['db' => ['enabled' => false]]);
        $this->assertFalse($event->filtersPass($this->app));

        $this->schedule->save(['db' => ['enabled' => true, 'time' => '07:00']]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    // ---- آخرین موفق و هشدار ----

    public function test_last_success_ignores_damaged_backups_and_overdue_follows_schedule(): void
    {
        $this->schedule->save(['db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00'], 'full' => ['enabled' => false]]);
        $good = $this->putBackup('db', '2026-11-10-03-00-05');
        $bad = $this->putBackup('db', '2026-11-11-03-00-05');
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY."/{$bad}.health.json", json_encode(['status' => 'damaged', 'checked_at' => '2026-11-11T03:10:00+03:30', 'problems' => ['x']]));

        $this->assertEquals($this->at('2026-11-10 03:00:05'), $this->schedule->lastSuccess('db'));
        $this->assertNotNull($good);

        // ساعت ۱۰ روز ۱۱: برنامه‌ی امروز ۰۳:۰۰ بوده و پشتیبان سالمی بعد از آن نیست
        $this->assertTrue($this->schedule->isOverdue('db', $this->at('2026-11-11 10:00')));
        // در مهلت (۳ ساعت بعد از ساعت اجرا) هنوز هشدار نیست
        $this->assertFalse($this->schedule->isOverdue('db', $this->at('2026-11-11 05:00')));
        // پشتیبان سالم امروز ساخته شود
        $this->putBackup('db', '2026-11-11-03-00-40');
        $this->assertFalse($this->schedule->isOverdue('db', $this->at('2026-11-11 10:00')));
    }

    // ---- نگهداری محلی ----

    public function test_local_retention_by_count_and_by_days_with_newest_always_kept(): void
    {
        $this->travelTo($this->at('2026-11-30 12:00'));
        $db = [$this->putBackup('db', '2026-10-01-03-00-00'), $this->putBackup('db', '2026-11-20-03-00-00'), $this->putBackup('db', '2026-11-28-03-00-00'), $this->putBackup('db', '2026-11-29-03-00-00')];

        // بر اساس تعداد: ۲ تا
        $this->schedule->save(['db' => ['enabled' => true, 'keep_mode' => 'count', 'keep_count' => 2]]);
        $this->assertEqualsCanonicalizing([$db[1], $db[0]], app(BackupRetention::class)->clean(dryRun: true));

        // بر اساس روز: ۱۵ روز؛ فقط اکتبر قدیمی است (۲۰ نوامبر ۱۰ روز پیش است)
        $this->schedule->save(['db' => ['enabled' => true, 'keep_mode' => 'days', 'keep_days' => 15]]);
        $this->assertSame([$db[0]], app(BackupRetention::class)->clean(dryRun: true));

        // همه‌ی نسخه‌ها از مدت قدیمی‌ترند: جدیدترین باز هم می‌ماند
        $this->schedule->save(['db' => ['enabled' => true, 'keep_mode' => 'days', 'keep_days' => 1]]);
        $this->travelTo($this->at('2026-12-30 12:00'));
        $this->assertEqualsCanonicalizing([$db[2], $db[1], $db[0]], app(BackupRetention::class)->clean(dryRun: true));
    }

    // ---- کپی بیرونی ----

    public function test_offsite_retention_is_separate_and_prunes_by_count_or_days_without_touching_other_files(): void
    {
        Storage::fake('s3');
        $disk = Storage::disk('s3');
        foreach (['2026-10-01-03-00-00', '2026-11-01-03-00-00', '2026-11-09-03-00-00'] as $stamp) {
            $disk->put("site/ava-news-db-{$stamp}.zip", 'z');
            $disk->put("site/ava-news-db-{$stamp}.meta.json", '{}');
        }
        $disk->put('site/ava-news-full-2026-11-09-02-30-00.zip', 'z');
        $disk->put('site/notes.txt', 'keep');
        $this->travelTo($this->at('2026-11-10 12:00'));

        // خاموش: هیچ‌چیز پاک نمی‌شود
        $this->assertSame([], app(OffsiteCopier::class)->prune());

        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'site', 'keep_mode' => 'count', 'keep_count' => 2]]]);
        $this->assertSame(['ava-news-db-2026-10-01-03-00-00'], app(OffsiteCopier::class)->prune(dryRun: true));
        $this->assertTrue($disk->exists('site/ava-news-db-2026-10-01-03-00-00.zip'), 'dry-run چیزی پاک نمی‌کند');

        $this->schedule->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'site', 'keep_mode' => 'days', 'keep_days' => 20]]]);
        app(OffsiteCopier::class)->prune();

        $this->assertFalse($disk->exists('site/ava-news-db-2026-10-01-03-00-00.zip'));
        $this->assertFalse($disk->exists('site/ava-news-db-2026-10-01-03-00-00.meta.json'));
        $this->assertTrue($disk->exists('site/ava-news-db-2026-11-01-03-00-00.zip'));
        $this->assertTrue($disk->exists('site/ava-news-full-2026-11-09-02-30-00.zip'));
        $this->assertTrue($disk->exists('site/notes.txt'));
    }

    public function test_offsite_off_by_default_enabled_by_panel_setting(): void
    {
        $this->assertFalse(app(OffsiteCopier::class)->enabled());
        $this->schedule->save(['destinations' => ['ftp' => ['enabled' => true, 'path' => 'a/b']]]);
        $this->assertTrue(app(OffsiteCopier::class)->enabled());
        $this->assertSame('a/b', $this->schedule->destination('ftp')['path']);
    }

    // ---- پنل ----

    public function test_only_super_admin_can_open_and_save_the_schedule_tab_and_it_is_logged(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->get(BackupManagement::getUrl())->assertForbidden();

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $this->get(BackupManagement::getUrl())->assertOk();

        Livewire::test(BackupManagement::class)
            ->call('showTab', 'schedule')
            ->assertSee('بکاپ بعدی')
            ->assertSee('مقصدهای بیرونی')
            ->fillForm(['db.frequency' => 'weekly', 'db.weekdays' => [6, 1], 'db.time' => '04:20', 'db.keep_mode' => 'days', 'db.keep_days' => 21, 'full.enabled' => false, 'destinations.s3.enabled' => true, 'destinations.s3.path' => 'my-site'])
            ->call('saveSchedule')
            ->assertHasNoFormErrors();

        $saved = app(BackupSchedule::class)->all();
        $this->assertSame('weekly', $saved['db']['frequency']);
        $this->assertSame([1, 6], $saved['db']['weekdays']);
        $this->assertSame('04:20', $saved['db']['time']);
        $this->assertSame(21, $saved['db']['keep_days']);
        $this->assertFalse($saved['full']['enabled']);
        $this->assertSame('my-site', $saved['destinations']['s3']['path']);
        $this->assertDatabaseHas('activity_log', ['event' => 'schedule_updated']);
    }

    public function test_status_panel_shows_next_run_last_success_and_overdue_warning(): void
    {
        $this->schedule->save(['db' => ['enabled' => true, 'frequency' => 'daily', 'time' => '03:00'], 'full' => ['enabled' => false]]);
        $this->travelTo($this->at('2026-11-11 10:00'));
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)->call('showTab', 'schedule')
            ->assertSee('هنوز ثبت نشده')
            ->assertSee('خاموش است')
            ->assertSee('عقب‌افتاده است');
    }
}
