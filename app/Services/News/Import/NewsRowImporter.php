<?php

namespace App\Services\News\Import;

use App\Enums\NewsType;
use App\Models\Category;
use App\Models\News;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use App\Services\News\NewsFormData;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use App\Services\News\RevisionRecorder;
use App\Services\News\TagService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Morilog\Jalali\CalendarUtils;
use Morilog\Jalali\Jalalian;
use Throwable;

/**
 * اعتبارسنجی و ساخت یک ردیف اکسل به‌صورت خبر «منتظر تأیید» (بدون تصویر).
 *
 * چرا از NewsFormData::save عبور می‌کند: همان پاک‌سازی HTML، نامک یکتا، قواعد دسته و نسخه انگلیسی فرم پنل،
 * بدون دو بار نوشتن منطق. ورود به وضعیت pending هم از NewsWorkflow::submit می‌گذرد (تاریخچه و لاگ).
 * هر ردیف در تراکنش جدا ساخته می‌شود؛ خطای یک ردیف چیزی از ردیف دیگر را خراب نمی‌کند.
 */
class NewsRowImporter
{
    private const MAX_TITLE = 255;

    private const MAX_LEAD = 600;

    /** سقف طول روتیتر؛ هم‌خوان با فرم پنل */
    private const MAX_KICKER = 120;

    private const MAX_TAGS = 10;

    private const MAX_TAG_NAME = 100;

    /** @var array<string, int|null> کش نامک دسته ← شناسه (یا null اگر نامعتبر) در طول یک ایمپورت */
    private array $categoryCache = [];

    /** @var array<string, true> کلید «تیتر|روز» ردیف‌های همین فایل برای تشخیص تکرار داخل فایل */
    private array $seenInFile = [];

    public function __construct(
        private readonly NewsFormData $formData,
        private readonly NewsWorkflow $workflow,
        private readonly ContentSanitizer $sanitizer,
        private readonly TagService $tags,
        private readonly RevisionRecorder $revisions,
    ) {}

    /**
     * @param  array<string, string|DateTimeInterface|null>  $row
     *
     * @throws RowImportException پیام فارسی برای گزارش ردیف
     */
    public function import(array $row, User $actor, ?int $importId = null): News
    {
        try {
            $data = $this->validated($row);
            $this->assertNotDuplicate($data['title_key'], $data['day']);

            return DB::transaction(fn (): News => $this->create($data, $actor, $importId));
        } catch (RowImportException $exception) {
            throw $exception;
        } catch (ValidationException $exception) {
            throw new RowImportException(implode(' ', array_map('strval', array_merge(...array_values($exception->errors())))));
        } catch (AdminActionException|NewsWorkflowException $exception) {
            throw new RowImportException($exception->getMessage());
        } catch (Throwable $exception) {
            // خطای غیرمنتظره در لاگ می‌ماند؛ به دبیر جزئیات فنی نشان داده نمی‌شود
            report($exception);
            Log::warning('News import row failed unexpectedly: '.$exception::class);

            throw new RowImportException('خطای غیرمنتظره در ثبت این ردیف رخ داد.');
        }
    }

    /**
     * @param  array<string, string|DateTimeInterface|null>  $row
     * @return array{
     *     title: string, kicker: string|null, kicker_en: string|null, lead: string|null, body: string, category_id: int, tags: list<string>, type: NewsType,
     *     published_at: CarbonInterface|null, is_breaking: bool, title_en: string|null, lead_en: string|null,
     *     body_en: string|null, title_key: string, day: string
     * }
     *
     * @throws RowImportException
     */
    private function validated(array $row): array
    {
        $title = $this->text($row['title_fa'] ?? null);
        if ($title === '') {
            throw new RowImportException('title_fa (تیتر فارسی) خالی است.');
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new RowImportException('title_fa بیش از '.self::MAX_TITLE.' نویسه است.');
        }

        $body = $this->sanitizer->html($this->text($row['body_fa'] ?? null));
        if ($body === '' || NewsFormData::isBlankHtml($body)) {
            throw new RowImportException('body_fa (متن فارسی) خالی است یا بعد از پاک‌سازی چیزی نمانده.');
        }

        $lead = $this->optionalLead($row['lead_fa'] ?? null, 'lead_fa');
        $kicker = $this->optionalKicker($row['kicker_fa'] ?? null, 'kicker_fa');
        [$titleEn, $leadEn, $bodyEn] = $this->english($row);
        // روتیتر انگلیسی هم مثل لید انگلیسی فقط وقتی نگه داشته می‌شود که نسخه‌ی انگلیسی (تیتر و متن) باشد
        $kickerEn = $titleEn === null ? null : $this->optionalKicker($row['kicker_en'] ?? null, 'kicker_en');
        $categoryId = $this->categoryId($this->text($row['category'] ?? null));
        $publishedAt = $this->publishedAt($row['published_at'] ?? null);

        return [
            'title' => $title,
            'kicker' => $kicker,
            'kicker_en' => $kickerEn,
            'lead' => $lead,
            'body' => $body,
            'category_id' => $categoryId,
            'tags' => $this->tagNames($this->text($row['tags'] ?? null)),
            'type' => $this->type($this->text($row['type'] ?? null)),
            'published_at' => $publishedAt,
            'is_breaking' => $this->boolean($row['is_breaking'] ?? null),
            'title_en' => $titleEn,
            'lead_en' => $leadEn,
            'body_en' => $bodyEn,
            'title_key' => $this->normalizeTitle($title),
            'day' => ($publishedAt ?? now())->toDateString(),
        ];
    }

    /**
     * نسخه انگلیسی: یا هیچ‌کدام، یا هر دو title_en و body_en (طبق قاعده «نسخه انگلیسی» فرم).
     *
     * @param  array<string, string|DateTimeInterface|null>  $row
     * @return array{0: string|null, 1: string|null, 2: string|null}
     *
     * @throws RowImportException
     */
    private function english(array $row): array
    {
        $title = $this->text($row['title_en'] ?? null);
        $body = $this->sanitizer->html($this->text($row['body_en'] ?? null));
        $lead = $this->optionalLead($row['lead_en'] ?? null, 'lead_en');
        $hasBody = $body !== '' && ! NewsFormData::isBlankHtml($body);

        if ($title === '' && ! $hasBody && $lead === null) {
            return [null, null, null];
        }

        if ($title === '' || ! $hasBody) {
            throw new RowImportException('برای نسخه انگلیسی، هر دو title_en و body_en لازم است.');
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new RowImportException('title_en بیش از '.self::MAX_TITLE.' نویسه است.');
        }

        return [$title, $lead, $body];
    }

    /** @throws RowImportException */
    private function optionalKicker(string|DateTimeInterface|null $value, string $column): ?string
    {
        $kicker = $this->sanitizer->singleLineText($this->text($value));

        if (mb_strlen($kicker) > self::MAX_KICKER) {
            throw new RowImportException("{$column} بیش از ".self::MAX_KICKER.' نویسه است.');
        }

        return $kicker === '' ? null : $kicker;
    }

    /** @throws RowImportException */
    private function optionalLead(string|DateTimeInterface|null $value, string $column): ?string
    {
        $lead = $this->sanitizer->plainText($this->text($value));

        if ($lead === '') {
            return null;
        }
        if (mb_strlen($lead) > self::MAX_LEAD) {
            throw new RowImportException("{$column} بیش از ".self::MAX_LEAD.' نویسه است.');
        }

        return $lead;
    }

    /**
     * نامک فارسی یا انگلیسی دسته؛ فقط دسته‌ای که در سایت دیده می‌شود (فعال، با والد فعال) پذیرفته می‌شود.
     *
     * @throws RowImportException
     */
    private function categoryId(string $slug): int
    {
        if ($slug === '') {
            throw new RowImportException('category (نامک دسته) خالی است.');
        }

        if (! array_key_exists($slug, $this->categoryCache)) {
            $id = Category::query()->publiclyVisible()
                ->where(fn ($query) => $query->where('slug_fa', $slug)->orWhere('slug_en', $slug))
                ->value('id');

            $this->categoryCache[$slug] = $id === null ? null : (int) $id;
        }

        return $this->categoryCache[$slug]
            ?? throw new RowImportException("دسته‌ای با نامک «{$slug}» پیدا نشد یا فعال نیست.");
    }

    /**
     * @return list<string>
     *
     * @throws RowImportException
     */
    private function tagNames(string $value): array
    {
        if ($value === '') {
            return [];
        }

        $names = [];
        foreach (preg_split('/[,،]/u', $value) ?: [] as $part) {
            $name = $this->sanitizer->singleLineText($part);
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > self::MAX_TAG_NAME) {
                throw new RowImportException('نام یک برچسب بیش از '.self::MAX_TAG_NAME.' نویسه است.');
            }
            $names[mb_strtolower($name)] = $name;
        }

        if (count($names) > self::MAX_TAGS) {
            throw new RowImportException('حداکثر '.self::MAX_TAGS.' برچسب برای هر خبر مجاز است.');
        }

        return array_values($names);
    }

    /** @throws RowImportException */
    private function type(string $value): NewsType
    {
        if ($value === '') {
            return NewsType::Text;
        }

        return NewsType::tryFrom(strtolower($value))
            ?? throw new RowImportException('type نامعتبر است؛ مقدارهای مجاز: '.implode('، ', array_keys(NewsType::options())).'.');
    }

    /** @throws RowImportException */
    private function boolean(string|DateTimeInterface|null $value): bool
    {
        $text = mb_strtolower($this->text($value));

        return match (true) {
            in_array($text, ['', '0', 'false', 'no', 'n', 'خیر', 'نه'], true) => false,
            in_array($text, ['1', 'true', 'yes', 'y', 'بله', 'آری'], true) => true,
            default => throw new RowImportException('is_breaking نامعتبر است؛ از 1 یا 0 استفاده کنید.'),
        };
    }

    /**
     * تاریخ شمسی «1405/08/12» یا «1405/08/12 14:30» (ارقام فارسی و جداکننده - و . هم پذیرفته می‌شود)
     * یا سلول تاریخ اکسل. خالی یعنی تاریخ انتشار بعداً تعیین می‌شود.
     *
     * @throws RowImportException
     */
    private function publishedAt(string|DateTimeInterface|null $value): ?CarbonInterface
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        $text = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '-' => '/', '.' => '/',
        ]);

        $invalid = new RowImportException('published_at نامعتبر است؛ قالب درست: 1405/08/12 14:30 (تاریخ شمسی).');

        if (preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})(?:\s+(\d{1,2}):(\d{2}))?$#', trim($text), $match) !== 1) {
            throw $invalid;
        }

        [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        $hour = isset($match[4]) ? (int) $match[4] : 0;
        $minute = isset($match[5]) ? (int) $match[5] : 0;

        if ($year < 1300 || $year > 1500 || $hour > 23 || $minute > 59 || ! CalendarUtils::isValidateJalaliDate($year, $month, $day)) {
            throw $invalid;
        }

        return CarbonImmutable::instance(
            Jalalian::fromFormat('Y/m/d H:i', sprintf('%04d/%02d/%02d %02d:%02d', $year, $month, $day, $hour, $minute))->toCarbon(),
        );
    }

    /**
     * تکراری: تیتر یکسان در همان روز، هم داخل همین فایل و هم در خبرهای موجود (حتی حذف‌شده).
     * چرا «همان روز»: خبر هم‌نام در روز دیگر می‌تواند خبر جدید باشد؛ ایمپورت دوباره‌ی همان فایل ردیف‌ها را رد می‌کند.
     *
     * @throws RowImportException
     */
    private function assertNotDuplicate(string $titleKey, string $day): void
    {
        $key = $titleKey.'|'.$day;

        if (isset($this->seenInFile[$key])) {
            throw new RowImportException('تکراری: تیتر یکسان در همین فایل و همان روز قبلاً آمده است.');
        }

        $exists = News::withTrashed()
            // سمت دیتابیس هم همان نرمال‌سازی (نیم‌فاصله، «ي/ك» عربی، فاصله‌های پیاپی) اعمال می‌شود تا تیتر ذخیره‌شده با تیتر فایل مقایسه‌پذیر باشد
            ->whereRaw("trim(regexp_replace(replace(replace(replace(json_unquote(json_extract(`title`, '$.fa')), '‌', ' '), 'ي', 'ی'), 'ك', 'ک'), '[[:space:]]+', ' ')) collate utf8mb4_unicode_ci = ?", [$titleKey])
            ->whereRaw('DATE(COALESCE(`published_at`, `created_at`)) = ?', [$day])
            ->exists();

        if ($exists) {
            throw new RowImportException('تکراری: خبری با همین تیتر در همان روز قبلاً ثبت شده است.');
        }

        $this->seenInFile[$key] = true;
    }

    /**
     * @param  array<string, mixed>  $data  خروجی validated()
     */
    private function create(array $data, User $actor, ?int $importId): News
    {
        /** @var NewsType $type */
        $type = $data['type'];
        /** @var CarbonInterface|null $publishedAt */
        $publishedAt = $data['published_at'];
        /** @var list<string> $tagNames */
        $tagNames = $data['tags'];
        $hasEnglish = $data['title_en'] !== null;

        $news = $this->formData->save(null, [
            'title' => ['fa' => $data['title'], 'en' => $data['title_en']],
            'kicker' => ['fa' => $data['kicker'], 'en' => $data['kicker_en']],
            'lead' => ['fa' => $data['lead'], 'en' => $data['lead_en']],
            'body' => ['fa' => $data['body'], 'en' => $data['body_en']],
            'category_id' => $data['category_id'],
            'type' => $type->value,
            'is_breaking' => $data['is_breaking'],
            'published_at' => $publishedAt?->toDateTimeString(),
            'en_enabled' => $hasEnglish,
        ], $actor);

        $news->tags()->sync($this->resolveTags($tagNames));
        $this->revisions->syncTags($news);

        // پیوند به ایمپورت برای نشان/فیلتر «منبع خبر»؛ بدون رویداد مدل تا به updated_at و تاریخچه دست نزند
        $importId === null || News::query()->whereKey($news->getKey())->toBase()->update(['news_import_id' => $importId]);

        return $this->workflow->submit($news, $actor);
    }

    /**
     * برچسب‌ها با نام فارسی پیدا یا ساخته می‌شوند (همان قواعد نامک برچسب‌های فرم).
     *
     * @param  list<string>  $names
     * @return list<int>
     */
    private function resolveTags(array $names): array
    {
        $ids = [];

        foreach ($names as $name) {
            $tag = Tag::query()->where('name->fa', $name)->first() ?? $this->tags->create(['name' => ['fa' => $name]]);
            $ids[] = (int) $tag->getKey();
        }

        return array_values(array_unique($ids));
    }

    private function text(string|DateTimeInterface|null $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** تیتر برای مقایسه تکراری: «ي/ك» عربی، فاصله‌های پیاپی و نیم‌فاصله یکسان می‌شود */
    private function normalizeTitle(string $title): string
    {
        $normalized = strtr($title, ['ي' => 'ی', 'ك' => 'ک', "\u{200C}" => ' ']);

        return (string) preg_replace('/\s+/u', ' ', trim($normalized));
    }
}
