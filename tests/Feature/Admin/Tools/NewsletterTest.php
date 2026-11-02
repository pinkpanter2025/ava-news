<?php

namespace Tests\Feature\Admin\Tools;

use App\Filament\Resources\NewsletterSubscribers\NewsletterSubscriberResource;
use App\Filament\Resources\NewsletterSubscribers\Pages\ListNewsletterSubscribers;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Newsletter\NewsletterExporter;
use App\Services\Newsletter\NewsletterService;
use App\Support\SpreadsheetSafe;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** خبرنامه: فیلتر، آمار، افزودن/حذف دستی، یکتایی، خروجی CSV و xlsx ایمن، دسترسی و لاگ */
class NewsletterTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeSubscriber(string $email, array $overrides = []): NewsletterSubscriber
    {
        return NewsletterSubscriber::create($overrides + ['email' => $email, 'confirmed_at' => now()]);
    }

    private function capture(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function test_access_by_role(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(NewsletterSubscriberResource::canAccess());
        $this->get(NewsletterSubscriberResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(NewsletterSubscriberResource::canAccess(), $role);
            $this->get(NewsletterSubscriberResource::getUrl())->assertOk();
        }
    }

    public function test_status_filters_and_email_search(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $active = $this->makeSubscriber('active@example.com');
        $unsubscribed = $this->makeSubscriber('gone@example.com', ['unsubscribed_at' => now()]);
        $unconfirmed = $this->makeSubscriber('new@example.com', ['confirmed_at' => null]);

        Livewire::test(ListNewsletterSubscribers::class)
            ->assertCanSeeTableRecords([$active, $unsubscribed, $unconfirmed])
            ->filterTable('status', 'active')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$unsubscribed, $unconfirmed]);

        Livewire::test(ListNewsletterSubscribers::class)
            ->filterTable('status', 'unsubscribed')
            ->assertCanSeeTableRecords([$unsubscribed])
            ->assertCanNotSeeTableRecords([$active, $unconfirmed]);

        Livewire::test(ListNewsletterSubscribers::class)
            ->filterTable('status', 'confirmed')
            ->assertCanSeeTableRecords([$active, $unsubscribed])
            ->assertCanNotSeeTableRecords([$unconfirmed]);

        Livewire::test(ListNewsletterSubscribers::class)
            ->searchTable('gone@')
            ->assertCanSeeTableRecords([$unsubscribed])
            ->assertCanNotSeeTableRecords([$active, $unconfirmed]);
    }

    public function test_heading_shows_total_confirmed_and_unsubscribed_counts(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->makeSubscriber('a@example.com');
        $this->makeSubscriber('b@example.com', ['unsubscribed_at' => now()]);
        $this->makeSubscriber('c@example.com', ['confirmed_at' => null]);

        $this->assertSame(['total' => 3, 'confirmed' => 2, 'unsubscribed' => 1], app(NewsletterService::class)->stats());

        Livewire::test(ListNewsletterSubscribers::class)
            ->assertSee('کل: ۳')
            ->assertSee('تأییدشده: ۲')
            ->assertSee('لغوشده: ۱');
    }

    public function test_manual_add_normalizes_confirms_and_rejects_duplicates(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNewsletterSubscribers::class)
            ->callAction(TestAction::make('create')->table(), ['email' => '  Reader@Example.COM '])
            ->assertHasNoActionErrors();

        $subscriber = NewsletterSubscriber::query()->sole();
        $this->assertSame('reader@example.com', $subscriber->email);
        $this->assertNotNull($subscriber->confirmed_at);
        $this->assertNull($subscriber->unsubscribed_at);

        // تکراری (با حروف بزرگ) در فرم و سرور رد می‌شود
        Livewire::test(ListNewsletterSubscribers::class)
            ->callAction(TestAction::make('create')->table(), ['email' => 'READER@example.com'])
            ->assertHasActionErrors(['email']);

        foreach (['not-an-email', "a@example.com\r\nBcc: x@example.com", ''] as $bad) {
            try {
                app(NewsletterService::class)->add($bad, $editor);
                $this->fail("ایمیل باید رد شود: {$bad}");
            } catch (AdminActionException) {
                $this->assertSame(1, NewsletterSubscriber::query()->count());
            }
        }

        $this->expectException(AdminActionException::class);
        app(NewsletterService::class)->add('reader@example.com', $editor);
    }

    public function test_manual_delete_is_a_real_delete_and_logs_a_masked_email(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $subscriber = $this->makeSubscriber('secret.person@example.com');

        Livewire::test(ListNewsletterSubscribers::class)->callTableAction('delete', $subscriber);

        $this->assertNull(NewsletterSubscriber::query()->find($subscriber->id));
        $log = Activity::query()->where('log_name', NewsletterService::LOG_NAME)->where('event', 'deleted')->sole();
        $this->assertSame('s***@example.com', $log->getProperty('email'));
        $this->assertStringNotContainsString('secret.person', (string) json_encode($log->properties));
        $this->assertSame($editor->id, $log->causer_id);
    }

    public function test_csv_export_content_status_and_logging(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $this->makeSubscriber('active@example.com');
        $this->makeSubscriber('gone@example.com', ['unsubscribed_at' => now()]);

        $csv = $this->capture(app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'csv', $editor));

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', substr($csv, 3)))));
        $this->assertSame('ایمیل,وضعیت,"تاریخ تأیید","تاریخ لغو اشتراک","تاریخ ثبت"', $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('active@example.com,فعال,', $csv);
        $this->assertStringContainsString('gone@example.com,"لغو شده",', $csv);

        // ثبت در لاگ فعالیت: چه کسی، چه قالبی، چند ردیف؛ بدون ایمیل
        $log = Activity::query()->where('log_name', NewsletterService::LOG_NAME)->where('event', 'exported')->sole();
        $this->assertSame($editor->id, $log->causer_id);
        $this->assertEquals(['format' => 'csv', 'rows' => 2], $log->properties->toArray());
    }

    public function test_exports_neutralize_formula_injection(): void
    {
        $editor = $this->makePanelUser('editor');
        $payloads = ['=cmd|calc@example.com', '+1@example.com', '-2@example.com', '@sum@example.com', "\tx@example.com"];
        foreach ($payloads as $email) {
            $this->makeSubscriber($email);
        }

        $csv = $this->capture(app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'csv', $editor));
        foreach (['=cmd|calc@example.com', '+1@example.com', '-2@example.com', '@sum@example.com'] as $email) {
            $this->assertStringContainsString("'".$email, $csv);
            $this->assertStringNotContainsString("\n".$email, $csv);
        }

        $path = tempnam(sys_get_temp_dir(), 'nl').'.xlsx';
        file_put_contents($path, $this->capture(app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'xlsx', $editor)));
        $emails = array_column($this->readXlsx($path), 0);
        @unlink($path);

        foreach ($payloads as $email) {
            $this->assertContains("'".$email, $emails);
            $this->assertNotContains($email, $emails);
        }

        $this->assertSame("'=1", SpreadsheetSafe::cell('=1'));
        $this->assertSame(5, SpreadsheetSafe::cell(5));
        $this->assertNull(SpreadsheetSafe::cell(null));
        $this->assertSame('ok', SpreadsheetSafe::cell('ok'));
    }

    public function test_xlsx_export_opens_and_rows_are_correct(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->makeSubscriber('one@example.com');
        $this->makeSubscriber('two@example.com', ['unsubscribed_at' => now()]);

        $content = $this->capture(app(NewsletterExporter::class)->download(NewsletterSubscriber::query()->orderBy('id'), 'xlsx', $editor));
        $this->assertStringStartsWith('PK', $content);

        $path = tempnam(sys_get_temp_dir(), 'nl').'.xlsx';
        file_put_contents($path, $content);
        $rows = $this->readXlsx($path);
        @unlink($path);

        $this->assertSame(['ایمیل', 'وضعیت', 'تاریخ تأیید', 'تاریخ لغو اشتراک', 'تاریخ ثبت'], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame(['one@example.com', 'فعال'], array_slice($rows[1], 0, 2));
        $this->assertSame(['two@example.com', 'لغو شده'], array_slice($rows[2], 0, 2));
    }

    public function test_large_export_streams_all_rows_in_chunks(): void
    {
        $editor = $this->makePanelUser('editor');
        $now = now();
        foreach (array_chunk(range(1, 2500), 500) as $chunk) {
            DB::table('newsletter_subscribers')->insert(array_map(
                fn (int $i): array => ['email' => "user{$i}@example.com", 'confirmed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
                $chunk,
            ));
        }

        $csv = $this->capture(app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'csv', $editor));

        // یک سطر سرستون + ۲۵۰۰ مشترک
        $this->assertSame(2501, substr_count($csv, "\n"));
        $this->assertStringContainsString('user2500@example.com', $csv);
    }

    public function test_export_follows_the_current_table_filters(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $this->makeSubscriber('active@example.com');
        $this->makeSubscriber('gone@example.com', ['unsubscribed_at' => now()]);

        Livewire::test(ListNewsletterSubscribers::class)
            ->filterTable('status', 'unsubscribed')
            ->callAction(TestAction::make('exportCsv')->table())
            ->assertFileDownloaded();

        $log = Activity::query()->where('event', 'exported')->sole();
        $this->assertSame(1, $log->getProperty('rows'));
    }

    public function test_export_requires_its_own_permission(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNewsletterSubscribers::class)
            ->assertActionVisible(TestAction::make('exportCsv')->table())
            ->assertActionVisible(TestAction::make('exportXlsx')->table());

        // دبیری که newsletter.export ندارد: فهرست را می‌بیند ولی خروجی ندارد، حتی با درخواست مستقیم
        Role::findByName('editor', 'web')->revokePermissionTo('newsletter.export');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $limited = User::query()->findOrFail($editor->id)->fresh();
        $this->assertNotNull($limited);
        $this->actingAs($limited, 'admin');

        Livewire::test(ListNewsletterSubscribers::class)
            ->assertActionHidden(TestAction::make('exportCsv')->table())
            ->assertActionHidden(TestAction::make('exportXlsx')->table());

        $this->expectException(AdminActionException::class);
        app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'csv', $limited);
    }

    public function test_invalid_export_format_is_rejected(): void
    {
        $this->expectException(AdminActionException::class);
        app(NewsletterExporter::class)->download(NewsletterSubscriber::query(), 'pdf', $this->makePanelUser('editor'));
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();

        return $rows;
    }
}
