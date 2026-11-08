<?php

namespace App\Services\Ai;

use App\Models\AiPromptVersion;
use App\Models\User;
use App\Support\PersianFormat;

/**
 * تاریخچه‌ی نسخه‌های دستورها: هر تغییر ذخیره‌شده یک ردیف جدید (با save مدل). فقط ۲۰ نسخه‌ی آخر هر دستور نگه داشته می‌شود.
 */
class PromptVersions
{
    public const KEEP = 20;

    /** ثبت نسخه‌ی تازه اگر متن با آخرین نسخه‌ی ثبت‌شده فرق دارد؛ true اگر ثبت شد */
    public function record(string $key, string $body, ?User $user): bool
    {
        $body = trim($body);
        $last = AiPromptVersion::query()->where('prompt_key', $key)->latest('id')->value('body');

        if ($last === $body) {
            return false;
        }

        $version = new AiPromptVersion(['prompt_key' => $key, 'body' => $body]);
        $version->user_id = $user?->id;
        $version->save();

        $stale = AiPromptVersion::query()->where('prompt_key', $key)->orderByDesc('id')->skip(self::KEEP)->take(100)->pluck('id');
        if ($stale->isNotEmpty()) {
            AiPromptVersion::query()->whereIn('id', $stale->all())->delete();
        }

        return true;
    }

    /**
     * فهرست نسخه‌ها برای انتخاب در فرم (جدیدترین اول).
     *
     * @return array<int, string> شناسه ← برچسب
     */
    public function options(string $key): array
    {
        $options = [];

        foreach (AiPromptVersion::query()->with('user:id,name')->where('prompt_key', $key)->latest('id')->limit(self::KEEP)->get() as $version) {
            $preview = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $version->body)), 0, 40);
            $options[$version->id] = PersianFormat::date($version->created_at ?? now(), 'j F Y H:i').' — '.($version->user_id === null ? 'سیستم' : $version->user->name).' — '.$preview.'…';
        }

        return $options;
    }

    public function body(string $key, int $versionId): ?string
    {
        $body = AiPromptVersion::query()->where('prompt_key', $key)->whereKey($versionId)->value('body');

        return is_string($body) ? $body : null;
    }
}
