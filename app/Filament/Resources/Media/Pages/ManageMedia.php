<?php

namespace App\Filament\Resources\Media\Pages;

use App\Filament\Resources\Media\MediaResource;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Media\ImageProcessor;
use App\Services\Media\MediaLibrary;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** کتابخانه رسانه با دکمه آپلود چندتایی */
class ManageMedia extends ManageRecords
{
    protected static string $resource = MediaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload')
                ->label('آپلود تصویر')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalHeading('آپلود تصویر')
                ->modalSubmitActionLabel('آپلود')
                ->visible(fn (): bool => MediaResource::canUpload())
                ->schema([
                    FileUpload::make('files')
                        ->label('تصاویر')
                        ->helperText('حداکثر '.PersianFormat::number(MediaLibrary::MAX_FILES_PER_UPLOAD).' تصویر JPG، PNG یا WebP تا ۵ مگابایت. هر تصویر به WebP تبدیل و در چند اندازه ذخیره می‌شود.')
                        ->multiple()
                        ->required()
                        ->maxFiles(MediaLibrary::MAX_FILES_PER_UPLOAD)
                        ->acceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
                        ->maxSize((int) (ImageProcessor::MAX_BYTES / 1024))
                        // فایل‌ها اینجا ذخیره نمی‌شوند؛ هر کدام جداگانه در MediaLibrary با ImageProcessor امن پردازش می‌شود
                        ->storeFiles(false),
                ])
                ->action(function (array $data): void {
                    $actor = Filament::auth()->user();
                    abort_unless($actor instanceof User, 403);

                    $files = [];
                    foreach ((array) ($data['files'] ?? []) as $file) {
                        if ($file instanceof TemporaryUploadedFile) {
                            $files[] = ['name' => $file->getClientOriginalName(), 'path' => (string) $file->getRealPath()];
                        }
                    }

                    try {
                        $result = app(MediaLibrary::class)->uploadMany($files, (int) $actor->getKey());
                    } catch (AdminActionException $exception) {
                        Notification::make()->danger()->title('آپلود انجام نشد')->body($exception->getMessage())->send();

                        return;
                    }

                    $uploaded = count($result['uploaded']);
                    $failed = count($result['failed']);

                    $notification = Notification::make()
                        ->title(PersianFormat::number($uploaded).' تصویر آپلود شد'.($failed > 0 ? ' و '.PersianFormat::number($failed).' تصویر رد شد' : ''))
                        ->color($failed === 0 ? 'success' : ($uploaded === 0 ? 'danger' : 'warning'));

                    if ($failed > 0) {
                        $notification->body(implode("\n", array_map(
                            fn (array $failure): string => $failure['name'].': '.$failure['reason'],
                            $result['failed'],
                        )));
                    }

                    $notification->send();
                }),
        ];
    }
}
