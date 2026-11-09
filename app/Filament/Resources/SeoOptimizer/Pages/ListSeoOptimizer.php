<?php

namespace App\Filament\Resources\SeoOptimizer\Pages;

use App\Filament\Resources\SeoOptimizer\SeoOptimizerResource;
use App\Jobs\RecalculateSeoScoresJob;
use App\Models\User;
use App\Services\Cache\SiteCache;
use App\Services\Media\BrandingStorage;
use App\Services\Media\InvalidImageException;
use App\Services\Seo\NewsSeoScorer;
use App\Services\Seo\PageMeta;
use App\Services\SettingService;
use App\Support\PersianFormat;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** فهرست بهینه‌ساز سئو + دکمه‌ی محاسبه‌ی دوباره‌ی امتیاز همه‌ی خبرها (در صف) */
class ListSeoOptimizer extends ListRecords
{
    protected static string $resource = SeoOptimizerResource::class;

    /** وضعیت آخرین محاسبه‌ی گروهی زیر عنوان صفحه */
    public function getSubheading(): string|Htmlable|null
    {
        $run = app(NewsSeoScorer::class)->lastRun();

        if ($run === null) {
            return 'هنوز محاسبه‌ی گروهی انجام نشده است.';
        }

        $started = isset($run['started_at']) && is_string($run['started_at']) ? PersianFormat::dateTime(CarbonImmutable::parse($run['started_at'])) : '—';
        $count = PersianFormat::number((int) ($run['processed'] ?? 0));

        return ($run['status'] ?? null) === 'running'
            ? "محاسبه در حال انجام است ({$count} خبر تا الان؛ شروع: {$started})."
            : "آخرین محاسبه‌ی گروهی: {$started} — {$count} خبر.";
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->metaTemplatesAction(),
            Action::make('recalculate')
                ->label('محاسبه دوباره امتیاز همه خبرها')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('محاسبه دوباره امتیاز سئو؟')
                ->modalDescription('امتیاز همه‌ی خبرها در صف دوباره حساب می‌شود. برای اجرا باید queue worker روشن باشد.')
                ->visible(fn (): bool => self::userCan('seo.recalculate'))
                ->action(function (): void {
                    abort_unless(self::userCan('seo.recalculate'), 403);

                    app(NewsSeoScorer::class)->markRun(['status' => 'running', 'processed' => 0, 'started_at' => now()->toIso8601String()]);
                    RecalculateSeoScoresJob::dispatch(0, 0, now()->toIso8601String());

                    Notification::make()->success()->title('محاسبه در صف قرار گرفت')->body('نتیجه را بعد از چند لحظه در همین صفحه ببینید.')->send();
                }),
        ];
    }

    /**
     * الگوی عنوان و توضیح متا برای هر نوع صفحه + تصویر پیش‌فرض اشتراک‌گذاری + حد صفحه‌ی عمیق.
     * چرا با دسترسی «محاسبه‌ی سئو»: همان نقشی که سئوی سایت را مدیریت می‌کند (سردبیر و مدیر کل).
     */
    private function metaTemplatesAction(): Action
    {
        $kinds = ['home' => 'صفحه اصلی', 'article' => 'خبر', 'category' => 'دسته', 'tag' => 'برچسب', 'author' => 'نویسنده', 'page' => 'صفحه ثابت'];
        $fields = [];
        foreach ($kinds as $kind => $label) {
            $fields[] = Section::make($label)->columns(2)->schema([
                TextInput::make("templates.{$kind}.title")->label('الگوی عنوان')->required()->maxLength(200)->extraInputAttributes(['dir' => 'auto']),
                TextInput::make("templates.{$kind}.description")->label('الگوی توضیح')->required()->maxLength(300)->extraInputAttributes(['dir' => 'auto']),
            ]);
        }

        return Action::make('metaTemplates')
            ->label('الگوی متای صفحه‌ها')
            ->icon(Heroicon::OutlinedCodeBracketSquare)
            ->color('gray')
            ->modalHeading('الگوی متای صفحه‌ها')
            ->modalDescription('جای نشانه‌ها: {title} عنوان صفحه، {site} نام سایت، {tagline} شعار، {description} توضیح خود صفحه (لید خبر و مانند آن)، {category} دسته. عنوان و توضیح سئوی اختصاصی هر خبر یا صفحه همیشه بر الگو مقدم است.')
            ->modalWidth('4xl')
            ->visible(fn (): bool => self::userCan('seo.recalculate'))
            ->fillForm(fn (): array => [
                'templates' => app(PageMeta::class)->templates(),
                'deep_page_from' => app(PageMeta::class)->deepPageFrom(),
                'default_image' => app(SettingService::class)->get('seo_default_image', ''),
            ])
            ->schema([
                ...$fields,
                TextInput::make('deep_page_from')->label('از این شماره‌ی صفحه به بعد، فهرست‌ها noindex شوند')->numeric()->minValue(2)->maxValue(50)->required()
                    ->helperText('صفحه‌های عمیق فهرست (دسته، برچسب، نویسنده) ارزش ایندکس ندارند؛ ربات همچنان لینک‌هایشان را دنبال می‌کند.'),
                FileUpload::make('default_image')->label('تصویر پیش‌فرض اشتراک‌گذاری')
                    ->helperText('وقتی صفحه تصویر خودش را ندارد در شبکه‌های اجتماعی نشان داده می‌شود (پیشنهاد: ۱۲۰۰×۶۳۰). اگر خالی بماند لوگوی سایت استفاده می‌شود. JPG، PNG یا WebP تا ۵ مگابایت.')
                    ->disk(BrandingStorage::DISK)
                    ->visibility('public')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(5120)
                    // مسیر از مرورگر می‌آید؛ فقط فایلی که خودمان ساخته‌ایم پذیرفته می‌شود
                    ->preventFilePathTampering(true, fn (string $file): bool => app(BrandingStorage::class)->isKnownPath($file))
                    ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): string {
                        try {
                            return app(BrandingStorage::class)->store((string) $file->getRealPath(), (int) Filament::auth()->id());
                        } catch (InvalidImageException $exception) {
                            throw ValidationException::withMessages(['default_image' => $exception->getMessage()]);
                        }
                    })
                    // فایل‌های آپلودشده هرگز از storage پاک نمی‌شوند؛ حذف از فرم فقط اتصال را برمی‌دارد
                    ->deleteUploadedFileUsing(fn () => null),
            ])
            ->action(function (array $data): void {
                abort_unless(self::userCan('seo.recalculate'), 403);

                $settings = app(SettingService::class);
                $settings->set(PageMeta::TEMPLATES_KEY, $data['templates']);
                $settings->set(PageMeta::DEEP_PAGE_KEY, (int) $data['deep_page_from']);
                $image = $data['default_image'] ?? '';
                $settings->set('seo_default_image', is_array($image) ? (string) (end($image) ?: '') : (string) $image);
                // خروجی صفحه‌های کش‌شده به الگو بستگی دارد
                app(SiteCache::class)->forgetAll();

                activity('settings')->causedBy(Filament::auth()->user())->event('updated')->withProperties(['keys' => ['seo_templates', 'seo_deep_page_from', 'seo_default_image']])->log('ذخیره الگوی متای سئو');
                Notification::make()->success()->title('الگوی متا ذخیره شد')->send();
            });
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability);
    }
}
