<?php

namespace App\Services\Ai\Pipeline;

use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\News;
use App\Models\RssItem;
use App\Models\Tag;
use App\Models\User;
use App\Services\News\NewsFormData;
use App\Support\Slug;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * ساخت خبر از نتیجه‌ی سرویس هوش مصنوعی: همیشه «منتظر تأیید» (هرگز منتشر نمی‌شود)، بدون تصویر (پس «نیاز به آپلود»)
 * و با نشان «خودکار».
 *
 * چرا از NewsFormData: همان پاک‌سازی HTML، نامک یکتا، نسخه‌ی انگلیسی و قواعد فرم پنل اینجا هم اجرا می‌شود.
 * لینک منبع فقط در ستون source_url (مخفی از JSON عمومی) می‌ماند و در متن خبر نمی‌آید.
 */
class AutoNewsCreator
{
    public function __construct(private readonly NewsFormData $formData) {}

    /**
     * @param  array<string, mixed>  $result  خروجی ساختاریافته‌ی سرویس
     *
     * @throws RuntimeException
     */
    public function create(RssItem $item, array $result): News
    {
        $author = $this->author();
        $data = $this->data($result, $this->categoryId($item, (string) ($result['category_slug'] ?? '')));

        return DB::transaction(function () use ($item, $result, $data, $author): News {
            $news = $this->formData->save(null, $data, $author);

            // وضعیت و نشان‌ها: ساخت مستقیم «منتظر تأیید»؛ انتشار فقط با تأیید انسان از NewsWorkflow
            $news->status = NewsStatus::Pending;
            $news->is_auto_generated = true;
            $news->rssItem()->associate($item);
            $news->source_url = $item->original_url;
            $news->save();

            $this->syncTags($news, $result);

            return $news;
        });
    }

    /**
     * بازنویسی واقعی یک خبر «متن خام منبع» با نتیجه‌ی هوش مصنوعی: متن جایگزین و قفل برداشته می‌شود؛ خبر «منتظر تأیید + نیاز به آپلود» می‌ماند.
     * دسته همان دسته‌ی فعلی خبر است مگر دسته‌ی پیشنهادی هوش مصنوعی معتبر باشد (خبرِ «بدون دسته» از این راه دسته می‌گیرد).
     *
     * @param  array<string, mixed>  $result
     */
    public function rewrite(News $news, array $result): News
    {
        $author = $this->author();
        $suggested = (string) ($result['category_slug'] ?? '') !== '' ? $this->visibleCategoryId((string) $result['category_slug']) : null;
        $data = $this->data($result, $suggested ?? $news->category_id);

        return DB::transaction(function () use ($news, $result, $data, $author): News {
            $saved = $this->formData->save($news, $data, $author);

            $saved->status = NewsStatus::Pending;
            $saved->is_raw_source = false;
            $saved->save();

            $this->syncTags($saved, $result);

            activity('news')->performedOn($saved)->event('raw_source_rewritten')->withProperties(['by' => 'ai'])->log('بازنویسی خبر «متن خام منبع» با هوش مصنوعی');

            return $saved;
        });
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function data(array $result, int $categoryId): array
    {
        $english = trim((string) ($result['title_en'] ?? '')) !== '' && trim((string) ($result['body_en_html'] ?? '')) !== '';

        return [
            'title' => ['fa' => (string) $result['title'], 'en' => $english ? (string) $result['title_en'] : null],
            'kicker' => ['fa' => (string) ($result['kicker'] ?? ''), 'en' => $english ? (string) ($result['kicker_en'] ?? '') : null],
            'lead' => ['fa' => (string) $result['lead'], 'en' => $english ? (string) ($result['lead_en'] ?? '') : null],
            'body' => ['fa' => (string) $result['body_html'], 'en' => $english ? (string) $result['body_en_html'] : null],
            'slug' => ['fa' => null, 'en' => null],
            'seo_title' => ['fa' => (string) $result['seo_title'], 'en' => null],
            'seo_description' => ['fa' => (string) $result['seo_description'], 'en' => null],
            'focus_keyword' => ['fa' => (string) $result['focus_keyword'], 'en' => null],
            'category_id' => $categoryId,
            'type' => 'text',
            'en_enabled' => $english,
        ];
    }

    /** @param  array<string, mixed>  $result */
    private function syncTags(News $news, array $result): void
    {
        $tagIds = $this->tagIds(is_array($result['tags'] ?? null) ? $result['tags'] : []);
        if ($tagIds !== []) {
            $news->tags()->sync($tagIds);
        }
    }

    /** دسته‌ی پیشنهادی هوش مصنوعی اگر معتبر و قابل‌نمایش بود (وگرنه null) */
    private function visibleCategoryId(string $slug): ?int
    {
        $id = Category::query()->publiclyVisible()->where('slug->fa', $slug)->value('id');

        return is_int($id) ? $id : null;
    }

    /** نویسنده‌ی خبر خودکار: کاربر سیستمی «تحریریه آوا نیوز» (بدون امکان ورود؛ EditorialUserSeeder) */
    private function author(): User
    {
        $author = User::query()->where('is_system', true)->where('is_active', true)->orderBy('id')->first();

        if ($author === null) {
            throw new RuntimeException('کاربر سیستمی «تحریریه آوا نیوز» وجود ندارد؛ DatabaseSeeder را اجرا کنید.');
        }

        return $author;
    }

    /** دسته‌ی پیشنهادی هوش مصنوعی اگر معتبر و فعال بود، وگرنه دسته‌ی پیش‌فرض فید */
    private function categoryId(RssItem $item, string $slug): int
    {
        if ($slug !== '') {
            $id = Category::query()->publiclyVisible()->where('slug->fa', $slug)->value('id');
            if (is_int($id)) {
                return $id;
            }
        }

        $feed = $item->feed;
        $default = $feed?->default_category_id;

        if ($default === null) {
            throw new RuntimeException('برای فید این خبر دسته‌ی پیش‌فرض تعریف نشده است.');
        }

        return $default;
    }

    /**
     * برچسب‌ها را بر اساس نام فارسی پیدا یا می‌سازد (هر کدام با save مدل).
     *
     * @param  array<int, mixed>  $names
     * @return list<int>
     */
    private function tagIds(array $names): array
    {
        $ids = [];

        foreach (array_slice($names, 0, 5) as $name) {
            $name = trim((string) $name);
            $slug = Slug::persian($name);
            if ($name === '' || $slug === '') {
                continue;
            }

            $tag = Tag::query()->where('slug', $slug)->first();
            if ($tag === null) {
                $tag = new Tag;
                $tag->setTranslation('name', 'fa', $name);
                $tag->slug = $slug;
                $tag->save();
            }

            $ids[] = $tag->id;
        }

        return array_values(array_unique($ids));
    }
}
