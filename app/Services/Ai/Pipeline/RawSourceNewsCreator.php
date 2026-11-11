<?php

namespace App\Services\Ai\Pipeline;

use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\News;
use App\Models\RssItem;
use App\Models\User;
use App\Services\Content\ContentSanitizer;
use App\Services\News\NewsFormData;
use App\Services\Rss\RssFullTextFetcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * خبر «متن خام منبع – نیاز به بازنویسی»: متن اصلی آیتم RSS (تیتر، لید و متن کامل منبع) بدون هیچ بازنویسی.
 *
 * همیشه «منتظر تأیید»، بدون تصویر و با نشان خودکار، و قفل‌شده: هیچ راهی برای انتشار یا زمان‌بندی نیست تا یا با هوش مصنوعی
 * واقعی بازنویسی شود (ava:rewrite-raw-news) یا دبیر دستی بازنویسی و تیک «متن را کامل بازنویسی کردم» را بزند.
 * متن با همان پاک‌سازی سایت (ContentSanitizer از مسیر NewsFormData) HTML امن می‌شود. لینک منبع فقط در source_url (فقط پنل).
 * اگر RSS فقط خلاصه دارد، متن کامل (فقط متن، بدون عکس) از صفحه‌ی خود منبع خوانده می‌شود (RssFullTextFetcher).
 */
class RawSourceNewsCreator
{
    /** نام دسته‌ی پنهانِ «بدون دسته» برای فیدی که دسته‌ی پیش‌فرض ندارد */
    public const NO_CATEGORY_NAME = 'بدون دسته';

    /** خلاصه‌ی RSS کوتاه‌تر از این (نویسه) برای خبر کافی نیست و متن کامل از منبع خوانده می‌شود */
    private const SHORT_BODY = 600;

    private const LEAD_LENGTH = 250;

    public function __construct(
        private readonly NewsFormData $formData,
        private readonly ContentSanitizer $sanitizer,
        private readonly RssFullTextFetcher $fetcher,
    ) {}

    /** @throws RuntimeException */
    public function create(RssItem $item, bool $fetchFull = true): News
    {
        $author = $this->author();
        $data = $this->data($item, $fetchFull) + ['category_id' => $this->visibleCategoryId($item)];

        return DB::transaction(fn (): News => $this->finish($this->formData->save(null, $data, $author), $item));
    }

    /** خبر موجود (مثلاً ساخته‌شده با fake) را با متن اصلی منبع جایگزین و قفل می‌کند؛ اگر منتشرشده بود از انتشار خارج می‌شود */
    public function convert(News $news, RssItem $item, bool $fetchFull = true): News
    {
        $author = $this->author();
        // تصویر فعلی (اگر هست) حفظ می‌شود
        $data = $this->data($item, $fetchFull) + ['category_id' => $news->category_id, 'featured_image' => $news->featuredMedia?->path];

        return DB::transaction(function () use ($news, $item, $data, $author): News {
            // اول قفل و خروج از انتشار؛ وگرنه ذخیره‌ی متن روی خبر زنده با قواعد خبر منتشرشده درگیر می‌شود
            $news->status = NewsStatus::Pending;
            $news->is_raw_source = true;
            $news->save();

            $saved = $this->formData->save($news, $data, $author);
            $saved->tags()->sync([]);

            return $this->finish($saved, $item);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function data(RssItem $item, bool $fetchFull): array
    {
        $text = trim((string) $item->original_body);

        // خلاصه‌ی کوتاه: متن کامل از صفحه‌ی منبع؛ اگر نشد، همان خلاصه می‌ماند
        if ($fetchFull && mb_strlen($text) < self::SHORT_BODY && (string) $item->original_url !== '') {
            $full = $this->fetcher->fetch((string) $item->original_url);
            $full !== null && mb_strlen($full) > mb_strlen($text) && $text = $full;
        }

        $title = $this->sanitizer->singleLineText((string) $item->original_title);
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R{1,}/u', $text) ?: []), fn (string $line): bool => $line !== ''));
        // بدون متن (خلاصه‌ی خالی و صفحه‌ی منبع در دسترس نیست): تیتر جای متن می‌نشیند تا خبر ساخته شود و دبیر متن را بیاورد
        $paragraphs === [] && $paragraphs = [$title];

        $html = implode('', array_map(fn (string $paragraph): string => '<p>'.e($paragraph).'</p>', $paragraphs));

        return [
            'title' => ['fa' => mb_substr($title, 0, 255), 'en' => null],
            'kicker' => ['fa' => '', 'en' => null],
            'lead' => ['fa' => Str::limit($paragraphs[0], self::LEAD_LENGTH, '…'), 'en' => null],
            'body' => ['fa' => $this->sanitizer->html($html), 'en' => null],
            'slug' => ['fa' => null, 'en' => null],
            'seo_title' => ['fa' => '', 'en' => null],
            'seo_description' => ['fa' => '', 'en' => null],
            'focus_keyword' => ['fa' => '', 'en' => null],
            'type' => 'text',
            'en_enabled' => false,
        ];
    }

    /** وضعیت و نشان‌ها: «منتظر تأیید» + خودکار + قفل متن خام؛ دسته از فید یا «بدون دسته» */
    private function finish(News $news, RssItem $item): News
    {
        $feedCategory = $item->feed?->default_category_id;

        $news->status = NewsStatus::Pending;
        $news->is_auto_generated = true;
        $news->is_raw_source = true;
        $news->rssItem()->associate($item);
        $news->source_url = $item->original_url;
        $news->category_id = $feedCategory ?? $this->noCategoryId();
        $news->save();

        return $news;
    }

    /** دسته‌ی پنهان (غیرفعال) «بدون دسته»؛ فقط یک‌بار ساخته می‌شود و در سایت دیده نمی‌شود */
    private function noCategoryId(): int
    {
        $existing = Category::query()->where('name->fa', self::NO_CATEGORY_NAME)->value('id');
        if (is_int($existing)) {
            return $existing;
        }

        $category = new Category;
        $category->setTranslation('name', 'fa', self::NO_CATEGORY_NAME);
        $category->setTranslation('slug', 'fa', 'bedune-daste');
        $category->is_active = false;
        $category->save();

        return $category->id;
    }

    /** NewsFormData فقط دسته‌ی قابل‌نمایش می‌پذیرد؛ برای ذخیره‌ی اولیه از دسته‌ی فید یا اولین دسته‌ی فعال استفاده می‌شود (بعداً در finish عوض می‌شود) */
    private function visibleCategoryId(RssItem $item): int
    {
        $feedCategory = $item->feed?->default_category_id;
        if ($feedCategory !== null && Category::query()->publiclyVisible()->whereKey($feedCategory)->exists()) {
            return $feedCategory;
        }

        $id = Category::query()->publiclyVisible()->orderBy('id')->value('id');
        if (! is_int($id)) {
            throw new RuntimeException('هیچ دسته‌ی فعالی برای ذخیره‌ی خبر وجود ندارد.');
        }

        return $id;
    }

    private function author(): User
    {
        $author = User::query()->where('is_system', true)->where('is_active', true)->orderBy('id')->first();

        if ($author === null) {
            throw new RuntimeException('کاربر سیستمی «تحریریه آوا نیوز» وجود ندارد؛ DatabaseSeeder را اجرا کنید.');
        }

        return $author;
    }
}
