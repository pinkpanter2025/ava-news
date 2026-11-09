<?php

namespace App\Services\Drafts;

use App\Models\FormDraft;
use App\Models\News;
use App\Models\Page;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * پیش‌نویس خودکار فرم‌های طولانی پنل (خبر و صفحه‌ی ثابت).
 *
 * - کلید فرم فقط از الگوی مجاز (news:new، news:12، page:new، page:3) تا کسی نتواند داده‌ی دلخواه زیر کلید دلخواه انبار کند؛
 * - کاربر فقط برای فرمی پیش‌نویس می‌سازد که اجازه‌ی ساخت/ویرایشش را دارد، و فقط پیش‌نویس خودش را می‌بیند؛
 * - فیلدهای فایل (آپلود موقت Livewire) ذخیره نمی‌شوند: آدرس موقت بعداً معتبر نیست و نباید بازیابی شود.
 */
class FormDrafts
{
    private const KEY_PATTERN = '/^(news|page):(new|[1-9]\d{0,9})$/';

    /** فیلدهای فایل فرم‌ها؛ در پیش‌نویس ذخیره نمی‌شوند */
    private const FILE_FIELDS = ['featured_image', 'avatar', 'image'];

    public static function isValidKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }

    public function canUseKey(User $user, string $key): bool
    {
        [$type, $id] = explode(':', $key, 2);
        $class = $type === 'news' ? News::class : Page::class;

        if ($id === 'new') {
            return $user->can('create', $class);
        }

        $record = $class::query()->find((int) $id);

        return $record !== null && $user->can('update', $record);
    }

    /** @param  array<string, mixed>  $data */
    public function save(User $user, string $key, array $data): FormDraft
    {
        $clean = $this->withoutFiles($data);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > FormDraft::MAX_BYTES) {
            throw new HttpException(413, 'پیش‌نویس بیش از حد بزرگ است.');
        }

        return FormDraft::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'form_key' => $key],
            ['data' => $clean, 'saved_at' => now()],
        );
    }

    public function find(User $user, string $key): ?FormDraft
    {
        return FormDraft::query()->where('user_id', $user->getKey())->where('form_key', $key)->first();
    }

    public function forget(User $user, string $key): void
    {
        FormDraft::query()->where('user_id', $user->getKey())->where('form_key', $key)->delete();
    }

    /** پیش‌نویس‌های رهاشده‌ی قدیمی‌تر از ۳۰ روز */
    public function prune(): int
    {
        return FormDraft::query()->where('saved_at', '<', now()->subDays(FormDraft::RETENTION_DAYS))->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withoutFiles(array $data): array
    {
        $data = array_diff_key($data, array_flip(self::FILE_FIELDS));

        array_walk_recursive($data, function (mixed &$value): void {
            // آدرس فایل موقت Livewire هرگز در پیش‌نویس نمی‌ماند
            if (is_string($value) && str_starts_with($value, 'livewire-file:')) {
                $value = null;
            }
        });

        return $data;
    }
}
