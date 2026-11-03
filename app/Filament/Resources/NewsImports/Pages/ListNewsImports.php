<?php

namespace App\Filament\Resources\NewsImports\Pages;

use App\Filament\Resources\NewsImports\NewsImportResource;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\News\Import\NewsImportReader;
use App\Services\News\Import\NewsImportService;
use App\Services\News\Import\NewsImportTemplate;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** فهرست ایمپورت‌ها + دکمه‌های دانلود فایل نمونه و آپلود فایل */
class ListNewsImports extends ListRecords
{
    protected static string $resource = NewsImportResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return 'خبرها با وضعیت «منتظر تأیید» و بدون تصویر وارد می‌شوند؛ تصویر را بعداً در ویرایش خبر بگذارید. حداکثر '
            .PersianFormat::number(NewsImportReader::MAX_ROWS).' ردیف در هر فایل.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sample')
                ->label('دانلود فایل نمونه')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn () => NewsImportTemplate::download()),
            Action::make('upload')
                ->label('آپلود فایل اکسل')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('primary')
                ->modalHeading('ایمپورت اخبار از اکسل')
                ->modalDescription('فایل xlsx با ستون‌های فایل نمونه. هر ردیف یک خبر؛ ردیف خطادار رد می‌شود و بقیه وارد می‌شوند.')
                ->modalSubmitActionLabel('شروع ایمپورت')
                ->schema([
                    FileUpload::make('file')
                        ->label('فایل اکسل (xlsx)')
                        ->required()
                        ->disk(NewsImportService::DISK)
                        ->directory(NewsImportService::DIRECTORY)
                        ->visibility('private')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(NewsImportService::MAX_KILOBYTES)
                        ->storeFileNamesIn('original_name')
                        ->maxFiles(1)
                        // فایل آپلودی هرگز از storage پاک نمی‌شود؛ حذف از فرم فقط اتصال را برمی‌دارد
                        ->deleteUploadedFileUsing(fn () => null),
                ])
                ->action(function (array $data, Action $action): void {
                    $user = Filament::auth()->user();
                    abort_unless($user instanceof User, 403);

                    $file = $data['file'] ?? null;
                    $path = is_array($file) ? (string) (reset($file) ?: '') : (string) $file;

                    try {
                        $import = app(NewsImportService::class)->start($path, (string) ($data['original_name'] ?? 'import.xlsx'), $user);

                        Notification::make()->success()->title('ایمپورت در صف پردازش قرار گرفت')
                            ->body('تعداد ردیف‌ها: '.PersianFormat::number($import->total_rows).'. نتیجه را در همین فهرست ببینید.')
                            ->send();
                    } catch (AdminActionException $exception) {
                        Notification::make()->danger()->title('ایمپورت شروع نشد')->body($exception->getMessage())->send();
                        $action->halt();
                    }
                }),
        ];
    }
}
