<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsImportStatus;
use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Filament\Resources\NewsImports\NewsImportResource;
use App\Filament\Resources\NewsImports\Pages\ListNewsImports;
use App\Jobs\ImportNewsJob;
use App\Models\Category;
use App\Models\News;
use App\Models\NewsImport;
use App\Models\Revision;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\News\Import\NewsImportReader;
use App\Services\News\Import\NewsImportService;
use App\Services\News\Import\NewsImportTemplate;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** ایمپورت اکسل اخبار: نمونه، اعتبارسنجی ردیف‌ها، گزارش خطا، تکراری، سقف ردیف، صف و دسترسی */
class NewsImportTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private Category $category;

    private string $slug;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        Storage::fake(NewsImportService::DISK);

        $this->category = $this->makeCategory();
        $this->slug = $this->category->getTranslation('slug', 'fa');
    }

    /**
     * ردیف معتبر؛ هر ستون با $overrides قابل تغییر است.
     *
     * @param  array<string, mixed>  $overrides
     * @return list<mixed>
     */
    private function row(array $overrides = []): array
    {
        $values = $overrides + [
            'kicker_fa' => '',
            'kicker_en' => '',
            'title_fa' => 'خبر آزمایشی',
            'lead_fa' => 'لید',
            'body_fa' => '<p>متن خبر</p>',
            'category' => $this->slug,
            'tags' => '',
            'type' => 'text',
            'published_at' => '1405/01/01 08:00',
            'is_breaking' => '0',
            'title_en' => '',
            'lead_en' => '',
            'body_en' => '',
        ];

        return array_map(fn (string $column): mixed => $values[$column], NewsImportTemplate::COLUMNS);
    }

    /**
     * فایل xlsx را روی دیسک خصوصی تستی می‌سازد و مسیر نسبی را برمی‌گرداند.
     *
     * @param  list<list<mixed>>  $rows
     * @param  list<string>|null  $headers
     */
    private function xlsx(array $rows, ?array $headers = null, string $name = 'import.xlsx'): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'imp');
        $writer = new Writer;
        $writer->openToFile($temp);
        $writer->addRow(Row::fromValues($headers ?? NewsImportTemplate::COLUMNS));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        $path = NewsImportService::DIRECTORY.'/'.$name;
        Storage::disk(NewsImportService::DISK)->put($path, (string) file_get_contents($temp));
        unlink($temp);

        return $path;
    }

    private function editor(): User
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        return $editor;
    }

    private function startImport(string $path, ?User $actor = null): NewsImport
    {
        return app(NewsImportService::class)->start($path, 'import.xlsx', $actor ?? $this->editor());
    }

    // ---- فایل نمونه ----

    public function test_sample_file_has_the_documented_columns_and_a_sample_row(): void
    {
        $response = NewsImportTemplate::download();
        $this->assertInstanceOf(StreamedResponse::class, $response);

        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
        $temp = tempnam(sys_get_temp_dir(), 'smp');
        file_put_contents($temp, $content);

        $reader = new Reader;
        $reader->open($temp);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($temp);

        $this->assertSame(NewsImportTemplate::COLUMNS, $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame(
            ['kicker_fa', 'title_fa', 'lead_fa', 'body_fa', 'category', 'tags', 'type', 'published_at', 'is_breaking', 'kicker_en', 'title_en', 'lead_en', 'body_en'],
            $rows[0],
        );
    }

    public function test_sample_file_can_be_imported_after_replacing_the_category(): void
    {
        $sample = NewsImportTemplate::sampleRow();
        $sample[array_search('category', NewsImportTemplate::COLUMNS, true)] = $this->slug;
        $path = $this->xlsx([$sample]);

        $import = $this->startImport($path);

        $this->assertSame(NewsImportStatus::Completed, $import->fresh()?->status);
        $this->assertSame(1, $import->fresh()?->imported_rows);
    }

    public function test_kicker_columns_are_imported_and_english_kicker_needs_the_english_version(): void
    {
        $path = $this->xlsx([
            $this->row(['kicker_fa' => 'گزارش ویژه', 'kicker_en' => 'Special', 'title_en' => 'English title', 'body_en' => '<p>English</p>']),
            $this->row(['title_fa' => 'خبر دوم', 'kicker_fa' => '<b>روتیتر</b> دوم', 'kicker_en' => 'Ignored without English']),
        ]);

        $this->assertSame(2, $this->startImport($path)->fresh()?->imported_rows);

        $first = News::query()->where('title->fa', 'خبر آزمایشی')->firstOrFail();
        $this->assertEquals(['fa' => 'گزارش ویژه', 'en' => 'Special'], $first->getTranslations('kicker'));
        $second = News::query()->where('title->fa', 'خبر دوم')->firstOrFail();
        $this->assertSame(['fa' => 'روتیتر دوم'], $second->getTranslations('kicker'));
    }

    // ---- ورود موفق ----

    public function test_valid_rows_become_pending_news_without_image(): void
    {
        $editor = $this->editor();
        $path = $this->xlsx([
            $this->row([
                'title_fa' => 'زلزله در شمال',
                'tags' => 'زلزله، امداد,زلزله',
                'type' => 'video',
                'is_breaking' => '1',
                'title_en' => 'Quake in the north',
                'body_en' => '<p>English text</p>',
            ]),
            $this->row(['title_fa' => 'خبر دوم', 'published_at' => '']),
        ]);

        $import = $this->startImport($path, $editor)->fresh();

        $this->assertSame(NewsImportStatus::Completed, $import?->status);
        $this->assertSame([2, 2, 0], [$import?->total_rows, $import?->imported_rows, $import?->failed_rows]);
        $this->assertNull($import?->errors);

        $first = News::query()->where('slug_fa', 'زلزله-در-شمال')->firstOrFail();
        $this->assertSame(NewsStatus::Pending, $first->status);
        $this->assertNull($first->featured_media_id);
        $this->assertSame($editor->id, $first->author_id);
        $this->assertSame($this->category->id, $first->category_id);
        $this->assertSame(NewsType::Video, $first->type);
        $this->assertTrue($first->is_breaking);
        $this->assertTrue($first->en_enabled);
        $this->assertSame('Quake in the north', $first->getTranslation('title', 'en'));
        $this->assertFalse($first->is_auto_generated);
        // تاریخ شمسی 1405/01/01 08:00 = 21 مارس 2026
        $this->assertSame('2026-03-21 08:00', $first->published_at?->format('Y-m-d H:i'));
        // برچسب تکراری یک‌بار و فارسی/عربی کاما هر دو جدا کننده
        $this->assertEqualsCanonicalizing(['زلزله', 'امداد'], $first->tags()->get()->map(fn (Tag $tag): string => $tag->getTranslation('name', 'fa'))->all());

        $second = News::query()->where('slug_fa', 'خبر-دوم')->firstOrFail();
        $this->assertFalse($second->en_enabled);
        $this->assertNull($second->published_at);
        $this->assertSame(NewsStatus::Pending, $second->status);
    }

    public function test_revision_with_tags_is_recorded_for_imported_news(): void
    {
        $path = $this->xlsx([$this->row(['tags' => 'اقتصاد'])]);

        $this->startImport($path);

        $news = News::query()->firstOrFail();
        $this->assertGreaterThan(0, Revision::query()->where('news_id', $news->id)->count());
        $tagIds = $news->tags()->pluck('tags.id')->map(fn ($id): int => (int) $id)->all();
        $this->assertSame($tagIds, Revision::query()->where('news_id', $news->id)->latest('id')->firstOrFail()->data['tag_ids'] ?? null);
    }

    public function test_existing_tag_is_reused_not_duplicated(): void
    {
        $tag = Tag::create(['name' => ['fa' => 'اقتصاد'], 'slug' => 'eghtesad']);
        $path = $this->xlsx([$this->row(['tags' => 'اقتصاد'])]);

        $this->startImport($path);

        $this->assertSame(1, Tag::query()->count());
        $this->assertSame([$tag->id], News::query()->firstOrFail()->tags()->pluck('tags.id')->map(fn ($id): int => (int) $id)->all());
    }

    // ---- پاک‌سازی HTML ----

    public function test_html_is_sanitized_like_the_news_form(): void
    {
        $path = $this->xlsx([$this->row([
            'body_fa' => '<p>متن</p><script>alert(1)</script><img src="x" onerror="alert(2)"><a href="javascript:alert(3)">لینک</a>',
            'lead_fa' => '<b>لید</b><script>x()</script>',
        ])]);

        $this->startImport($path);

        $news = News::query()->firstOrFail();
        $body = $news->getTranslation('body', 'fa');
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onerror', $body);
        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringContainsString('متن', $body);
        $this->assertStringNotContainsString('<', $news->getTranslation('lead', 'fa'));
    }

    // ---- اعتبارسنجی ردیف‌ها و گزارش ----

    public function test_bad_rows_are_reported_with_row_numbers_and_good_rows_are_still_imported(): void
    {
        $inactive = $this->makeCategory('غیرفعال', null, false);
        $path = $this->xlsx([
            $this->row(['title_fa' => 'سالم اول']),                                          // ردیف ۲
            $this->row(['title_fa' => '']),                                                   // ردیف ۳
            $this->row(['title_fa' => 'دسته بد', 'category' => 'no-such-category']),          // ردیف ۴
            $this->row(['title_fa' => 'نوع بد', 'type' => 'movie']),                          // ردیف ۵
            $this->row(['title_fa' => 'تاریخ بد', 'published_at' => '2026-13-45']),           // ردیف ۶
            $this->row(['title_fa' => 'فقط تیتر انگلیسی', 'title_en' => 'Only title']),       // ردیف ۷
            $this->row(['title_fa' => 'دسته غیرفعال', 'category' => $inactive->getTranslation('slug', 'fa')]), // ردیف ۸
            $this->row(['title_fa' => 'فوری بد', 'is_breaking' => 'maybe']),                  // ردیف ۹
            $this->row(['title_fa' => 'بدنه خالی', 'body_fa' => '<script>x</script>']),       // ردیف ۱۰
            $this->row(['title_fa' => 'سالم آخر']),                                           // ردیف ۱۱
        ]);

        $import = $this->startImport($path)->fresh();

        $this->assertSame([10, 2, 8], [$import?->total_rows, $import?->imported_rows, $import?->failed_rows]);
        $errors = collect($import?->errors)->keyBy('row');
        $this->assertSame([3, 4, 5, 6, 7, 8, 9, 10], $errors->keys()->sort()->values()->all());
        $this->assertStringContainsString('title_fa', $errors[3]['message']);
        $this->assertStringContainsString('no-such-category', $errors[4]['message']);
        $this->assertStringContainsString('type', $errors[5]['message']);
        $this->assertStringContainsString('published_at', $errors[6]['message']);
        $this->assertStringContainsString('title_en', $errors[7]['message']);
        $this->assertStringContainsString('فعال نیست', $errors[8]['message']);
        $this->assertStringContainsString('is_breaking', $errors[9]['message']);
        $this->assertStringContainsString('body_fa', $errors[10]['message']);

        $this->assertSame(['سالم اول', 'سالم آخر'], News::query()->orderBy('id')->get()->map(fn (News $news): string => $news->getTranslation('title', 'fa'))->all());
    }

    public function test_a_failed_row_leaves_no_half_created_news_or_tags(): void
    {
        // برچسب‌ها داخل تراکنش ردیف ساخته می‌شوند؛ ردیف رد‌شده در اعتبارسنجی هیچ برچسبی نمی‌سازد
        $path = $this->xlsx([$this->row(['tags' => 'برچسب نو', 'type' => 'movie'])]);

        $this->startImport($path);

        $this->assertSame(0, News::query()->count());
        $this->assertSame(0, Tag::query()->count());
    }

    public function test_too_many_tags_and_long_title_are_rejected(): void
    {
        $path = $this->xlsx([
            $this->row(['title_fa' => 'برچسب زیاد', 'tags' => implode('،', range(1, 11))]),
            $this->row(['title_fa' => str_repeat('الف', 100)]),
        ]);

        $import = $this->startImport($path)->fresh();

        $this->assertSame(2, $import?->failed_rows);
        $this->assertSame(0, News::query()->count());
    }

    public function test_persian_digits_and_dash_separator_are_accepted_in_dates(): void
    {
        $path = $this->xlsx([$this->row(['published_at' => '۱۴۰۵-۰۱-۰۲ ۰۹:۱۵'])]);

        $this->startImport($path);

        $this->assertSame('2026-03-22 09:15', News::query()->firstOrFail()->published_at?->format('Y-m-d H:i'));
    }

    public function test_category_can_be_given_by_english_slug_too(): void
    {
        $path = $this->xlsx([$this->row(['category' => $this->category->getTranslation('slug', 'en')])]);

        $this->startImport($path);

        $this->assertSame($this->category->id, News::query()->firstOrFail()->category_id);
    }

    // ---- تکراری ----

    public function test_same_title_on_the_same_day_is_rejected_inside_the_file_and_against_existing_news(): void
    {
        $path = $this->xlsx([
            $this->row(['title_fa' => 'خبر تکراری']),
            $this->row(['title_fa' => 'خبر  تکراري']), // «ي» عربی و فاصله‌ی اضافه: همان تیتر
            $this->row(['title_fa' => 'خبر تکراری', 'published_at' => '1405/01/02 08:00']), // روز دیگر: مجاز
        ]);

        $import = $this->startImport($path)->fresh();

        $this->assertSame(2, $import?->imported_rows);
        $this->assertSame([3], collect($import?->errors)->pluck('row')->all());
        $this->assertStringContainsString('تکراری', collect($import?->errors)->firstOrFail()['message']);

        // ایمپورت دوباره‌ی همان فایل: هیچ خبر جدیدی ساخته نمی‌شود
        $second = $this->startImport($this->xlsx([
            $this->row(['title_fa' => 'خبر تکراری']),
            $this->row(['title_fa' => 'خبر تکراری', 'published_at' => '1405/01/02 08:00']),
        ], null, 'again.xlsx'))->fresh();

        $this->assertSame(0, $second?->imported_rows);
        $this->assertSame(2, $second?->failed_rows);
        $this->assertSame(2, News::query()->count());
    }

    public function test_trashed_news_still_counts_as_duplicate(): void
    {
        $editor = $this->editor();
        $this->startImport($this->xlsx([$this->row(['title_fa' => 'حذف‌شده'])]), $editor);
        News::query()->firstOrFail()->delete();

        $import = $this->startImport($this->xlsx([$this->row(['title_fa' => 'حذف‌شده'])], null, 'two.xlsx'), $editor)->fresh();

        $this->assertSame(1, $import?->failed_rows);
    }

    // ---- فایل نامعتبر ----

    public function test_file_with_more_than_500_rows_is_refused_up_front(): void
    {
        $rows = array_fill(0, NewsImportReader::MAX_ROWS + 1, $this->row());
        $path = $this->xlsx($rows);

        $this->expectException(AdminActionException::class);
        $this->expectExceptionMessage((string) NewsImportReader::MAX_ROWS);

        try {
            $this->startImport($path);
        } finally {
            $this->assertSame(0, NewsImport::query()->count());
            $this->assertSame(0, News::query()->count());
        }
    }

    public function test_file_without_required_columns_or_rows_is_refused(): void
    {
        $this->editor();

        foreach ([
            $this->xlsx([['x']], ['title_fa'], 'a.xlsx'),
            $this->xlsx([], null, 'b.xlsx'),
        ] as $path) {
            try {
                $this->startImport($path);
                $this->fail('فایل نامعتبر باید رد شود.');
            } catch (AdminActionException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $this->assertSame(0, NewsImport::query()->count());
    }

    public function test_non_xlsx_file_is_refused(): void
    {
        $this->editor();
        $path = NewsImportService::DIRECTORY.'/fake.xlsx';
        Storage::disk(NewsImportService::DISK)->put($path, 'این یک فایل اکسل نیست');

        $this->expectException(AdminActionException::class);

        $this->startImport($path);
    }

    public function test_path_outside_the_import_directory_is_refused(): void
    {
        $this->editor();
        Storage::disk(NewsImportService::DISK)->put('secret.xlsx', 'x');

        foreach (['secret.xlsx', NewsImportService::DIRECTORY.'/../secret.xlsx', 'imports/news/sub/dir.xlsx', '../.env', 'imports/news/missing.xlsx'] as $path) {
            try {
                $this->startImport($path);
                $this->fail("مسیر {$path} باید رد شود.");
            } catch (AdminActionException) {
                $this->assertSame(0, NewsImport::query()->count());
            }
        }
    }

    public function test_unknown_columns_are_ignored_and_column_order_does_not_matter(): void
    {
        $headers = ['extra', 'body_fa', 'category', 'title_fa'];
        $path = $this->xlsx([['ignored', '<p>متن</p>', $this->slug, 'خبر با ستون اضافه']], $headers);

        $this->startImport($path);

        $this->assertSame('خبر با ستون اضافه', News::query()->firstOrFail()->getTranslation('title', 'fa'));
    }

    // ---- صف و دسترسی ----

    public function test_import_runs_in_the_queue_and_uploaded_file_is_kept(): void
    {
        Queue::fake();
        $path = $this->xlsx([$this->row()]);

        $import = $this->startImport($path);

        Queue::assertPushed(ImportNewsJob::class, fn (ImportNewsJob $job): bool => $job->importId === $import->id);
        $this->assertSame(NewsImportStatus::Queued, $import->fresh()?->status);
        $this->assertSame(0, News::query()->count());

        // اجرای job (مثل worker) خبر می‌سازد؛ فایل آپلودی پاک نمی‌شود
        (new ImportNewsJob($import->id))->handle(app(NewsImportService::class));

        $this->assertSame(NewsImportStatus::Completed, $import->fresh()?->status);
        $this->assertSame(1, News::query()->count());
        Storage::disk(NewsImportService::DISK)->assertExists($path);
    }

    public function test_job_failure_marks_the_import_as_failed(): void
    {
        Queue::fake();
        $import = $this->startImport($this->xlsx([$this->row()]));

        (new ImportNewsJob($import->id))->failed(new \RuntimeException('boom'));

        $this->assertSame(NewsImportStatus::Failed, $import->fresh()?->status);
        $this->assertNotNull($import->fresh()?->error_message);
    }

    public function test_import_by_a_user_who_lost_permission_before_processing_fails(): void
    {
        Queue::fake();
        $editor = $this->editor();
        $import = $this->startImport($this->xlsx([$this->row()]), $editor);
        $editor->forceFill(['is_active' => false])->save();

        (new ImportNewsJob($import->id))->handle(app(NewsImportService::class));

        $this->assertSame(NewsImportStatus::Failed, $import->fresh()?->status);
        $this->assertSame(0, News::query()->count());
    }

    public function test_reporter_cannot_import_and_cannot_open_the_page(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');
        $path = $this->xlsx([$this->row()]);

        try {
            app(NewsImportService::class)->start($path, 'x.xlsx', $reporter);
            $this->fail('خبرنگار اجازه ایمپورت ندارد.');
        } catch (AdminActionException) {
            $this->assertSame(0, NewsImport::query()->count());
        }

        $this->get(NewsImportResource::getUrl())->assertForbidden();
    }

    public function test_editor_sees_the_page_the_sample_button_and_the_error_report(): void
    {
        $editor = $this->editor();
        $import = $this->startImport($this->xlsx([
            $this->row(['title_fa' => 'سالم']),
            $this->row(['title_fa' => '']),
        ]), $editor);

        $this->get(NewsImportResource::getUrl())->assertOk();

        Livewire::test(ListNewsImports::class)
            ->assertSuccessful()
            ->assertActionVisible(TestAction::make('sample'))
            ->assertActionVisible(TestAction::make('upload'))
            ->assertCanSeeTableRecords([$import])
            ->assertTableActionVisible('report', $import);

        // محتوای مودال گزارش (Blade) شماره ردیف و دلیل خطا را نشان می‌دهد
        $html = view('filament.admin.news-import-report', ['import' => $import->fresh()])->render();
        $this->assertStringContainsString('title_fa', $html);
        $this->assertStringContainsString('ردیف اکسل', $html);
    }

    public function test_report_escapes_html_in_error_messages(): void
    {
        $editor = $this->editor();
        $import = NewsImport::create([
            'user_id' => $editor->id,
            'original_name' => 'x.xlsx',
            'path' => NewsImportService::DIRECTORY.'/x.xlsx',
            'status' => NewsImportStatus::Completed,
            'total_rows' => 1,
            'failed_rows' => 1,
            'errors' => [['row' => 2, 'message' => '<script>alert(1)</script>']],
        ]);

        $html = view('filament.admin.news-import-report', ['import' => $import->fresh()])->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_file_path_is_hidden_from_json(): void
    {
        $import = NewsImport::create(['original_name' => 'x.xlsx', 'path' => NewsImportService::DIRECTORY.'/x.xlsx']);

        $this->assertArrayNotHasKey('path', $import->toArray());
    }
}
