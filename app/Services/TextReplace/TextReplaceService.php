<?php

namespace App\Services\TextReplace;

use App\Jobs\RunTextReplacement;
use App\Models\News;
use App\Models\TextReplacementChange;
use App\Models\TextReplacementRun;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\Redirects\RedirectService;
use App\Services\SettingService;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Throwable;

/**
 * ابزار «جایگزینی متن» (فقط مدیر کل): پیش‌نمایش ← اجرا در صف ← برگرداندن.
 *
 * چرا همه‌ی ذخیره‌ها از مسیر مدل: پاک‌سازی HTML، نسخه‌ی تاریخچه‌ی خبر، ریدایرکت نامک خبر، کش سایت و ایندکس جستجو همه
 * در observerها و مدل‌اند؛ ابزار هیچ‌کدام را دور نمی‌زند. تنظیمات هم فقط از SettingService عوض می‌شوند.
 *
 * @phpstan-import-type Source from ReplaceCatalog
 */
class TextReplaceService
{
    /** سقف موارد نمایش داده‌شده در پیش‌نمایش؛ اجرا همیشه روی همه‌ی موارد (به‌جز تیک‌برداشته‌ها) است */
    public const PREVIEW_LIMIT = 500;

    public const MAX_TEXT = 500;

    public function __construct(
        private readonly SettingService $settings,
        private readonly RedirectService $redirects,
        private readonly SiteCache $siteCache,
    ) {}

    /**
     * @param  array{whole_word?: bool, case_sensitive?: bool, scopes?: list<string>, slugs?: bool}  $options
     * @return array{items: list<array{key: string, scope: string, record: string, field: string, locale: string, count: int, before: string, after: string}>, total_items: int, total_occurrences: int, truncated: bool}
     *
     * @throws AdminActionException
     */
    public function preview(string $find, string $replace, array $options): array
    {
        $pattern = $this->pattern($find, $replace, $options);
        $scopes = $this->scopes($options);
        $slugs = (bool) ($options['slugs'] ?? false);

        $items = [];
        $totalItems = 0;
        $totalOccurrences = 0;

        $collect = function (string $key, string $scope, string $record, string $field, string $locale, string $value, bool $html, int $count) use ($pattern, &$items, &$totalItems, &$totalOccurrences): void {
            $totalItems++;
            $totalOccurrences += $count;
            if (count($items) >= self::PREVIEW_LIMIT) {
                return;
            }
            $snippet = $pattern->snippet($value, $html) ?? ['before' => '', 'after' => ''];
            $items[] = ['key' => $key, 'scope' => $scope, 'record' => $record, 'field' => $field, 'locale' => $locale, 'count' => $count] + $snippet;
        };

        foreach (ReplaceCatalog::sourcesFor($scopes) as $sourceKey => $source) {
            $this->eachRecord($source, function (Model $record) use ($sourceKey, $source, $slugs, $pattern, $collect): void {
                foreach ($this->fieldMatches($source, $record, $pattern, $slugs) as [$field, $locale, $value, $kind, $count]) {
                    $collect(ReplaceCatalog::itemKey($sourceKey, $record->getKey(), $field, $locale), $source['scope'], $source['label'].': '.ReplaceCatalog::recordName($source, $record),
                        $source['fields'][$field][0], $locale, $value, $kind === 'html', $count);
                }
            });
        }

        if (in_array('settings', $scopes, true)) {
            foreach ($this->settingMatches($pattern) as [$key, $locale, $value, $count]) {
                $collect(ReplaceCatalog::itemKey('settings', $key, 'value', $locale), 'settings', 'تنظیمات: '.ReplaceCatalog::SETTINGS[$key][0], ReplaceCatalog::SETTINGS[$key][0], $locale, $value, false, $count);
            }
        }

        return ['items' => $items, 'total_items' => $totalItems, 'total_occurrences' => $totalOccurrences, 'truncated' => $totalItems > count($items)];
    }

    /**
     * ساخت اجرا و فرستادن به صف (فقط بعد از تأیید مدیر).
     *
     * @param  array{whole_word?: bool, case_sensitive?: bool, scopes?: list<string>, slugs?: bool}  $options
     * @param  list<string>  $excluded  کلید موارد تیک‌برداشته در پیش‌نمایش
     *
     * @throws AdminActionException
     */
    public function start(string $find, string $replace, array $options, array $excluded, User $actor): TextReplacementRun
    {
        $this->pattern($find, $replace, $options);

        if (TextReplacementRun::query()->whereIn('status', [TextReplacementRun::STATUS_PENDING, TextReplacementRun::STATUS_RUNNING])->exists()) {
            throw new AdminActionException('یک جایگزینی دیگر در حال اجراست؛ بعد از پایان آن دوباره امتحان کنید.');
        }

        $run = TextReplacementRun::query()->create([
            'user_id' => $actor->id,
            'find' => $find,
            'replace' => $replace,
            'options' => [
                'whole_word' => (bool) ($options['whole_word'] ?? false),
                'case_sensitive' => (bool) ($options['case_sensitive'] ?? false),
                'scopes' => $this->scopes($options),
                'slugs' => (bool) ($options['slugs'] ?? false),
                'excluded' => array_values(array_unique(array_filter($excluded, 'is_string'))),
            ],
            'status' => TextReplacementRun::STATUS_PENDING,
        ]);

        RunTextReplacement::dispatch($run->id);

        return $run;
    }

    /** اجرای واقعی (از صف): رکورد به رکورد، هر رکورد با یک ذخیره (یک نسخه‌ی تاریخچه برای هر خبر) */
    public function execute(TextReplacementRun $run): void
    {
        if ($run->status !== TextReplacementRun::STATUS_PENDING) {
            return;
        }

        $options = $run->options;
        $pattern = new TextPattern($run->find, $run->replace, $options['whole_word'], $options['case_sensitive']);
        $excluded = array_flip($options['excluded']);
        $sources = ReplaceCatalog::sourcesFor($options['scopes']);
        $withSettings = in_array('settings', $options['scopes'], true);

        $total = array_sum(array_map(fn (array $source): int => $this->query($source)->count(), $sources)) + ($withSettings ? 1 : 0);
        $run->forceFill(['status' => TextReplacementRun::STATUS_RUNNING, 'started_at' => now(), 'total' => $total])->save();

        try {
            foreach ($sources as $sourceKey => $source) {
                $this->eachRecord($source, function (Model $record) use ($run, $sourceKey, $source, $pattern, $options, $excluded): void {
                    $this->replaceInRecord($run, $sourceKey, $source, $record, $pattern, $options['slugs'], $excluded);
                    $this->tick($run);
                });
            }

            if ($withSettings) {
                $this->replaceInSettings($run, $pattern, $excluded);
                $this->tick($run, force: true);
            }
        } catch (Throwable $exception) {
            report($exception);
            $run->forceFill(['status' => TextReplacementRun::STATUS_FAILED, 'error' => mb_substr($exception->getMessage(), 0, 500), 'finished_at' => now()])->save();
            $this->refreshSite();

            return;
        }

        $run->forceFill(['status' => TextReplacementRun::STATUS_DONE, 'processed' => $run->total, 'finished_at' => now()])->save();
        $this->refreshSite();

        activity('text_replace')
            ->causedBy($run->user)
            ->performedOn($run)
            ->event('text_replaced')
            ->withProperties(['find' => $run->find, 'replace' => $run->replace, 'changed' => $run->changed, 'occurrences' => $run->occurrences, 'scopes' => $options['scopes'], 'slugs' => $options['slugs']])
            ->log('جایگزینی متن: «'.mb_strimwidth($run->find, 0, 60, '…').'» ← «'.mb_strimwidth($run->replace, 0, 60, '…').'» در '.$run->changed.' فیلد');
    }

    /**
     * برگرداندن یک اجرا. فیلدی که بعد از اجرا دستی تغییر کرده (متنش دیگر همان «بعد» نیست) دست نمی‌خورد تا کار کسی
     * از بین نرود؛ شمار آن‌ها برگردانده می‌شود.
     *
     * @return array{reverted: int, skipped: int}
     *
     * @throws AdminActionException
     */
    public function revert(TextReplacementRun $run, User $actor): array
    {
        if (! $run->canBeReverted()) {
            throw new AdminActionException('این جایگزینی قابل برگرداندن نیست (هنوز تمام نشده، تغییری نداشته یا قبلاً برگردانده شده).');
        }

        $result = ['reverted' => 0, 'skipped' => 0];
        $byRecord = [];
        foreach ($run->changes()->where('reverted', false)->orderBy('id')->get() as $change) {
            $parsed = ReplaceCatalog::parseKey($change->item_key);
            if ($parsed !== null) {
                $byRecord[$parsed['source'].'|'.$parsed['id']][] = [$parsed, $change];
            }
        }

        foreach ($byRecord as $changes) {
            $this->revertRecord($changes, $result);
        }

        $run->forceFill(['status' => TextReplacementRun::STATUS_REVERTED, 'reverted_at' => now(), 'reverted_by' => $actor->id])->save();
        $this->refreshSite();

        activity('text_replace')
            ->causedBy($actor)
            ->performedOn($run)
            ->event('text_replace_reverted')
            ->withProperties($result)
            ->log('برگرداندن جایگزینی متن #'.$run->id.': '.$result['reverted'].' فیلد برگشت'.($result['skipped'] > 0 ? '، '.$result['skipped'].' فیلد چون بعداً ویرایش شده بود دست نخورد' : ''));

        return $result;
    }

    /**
     * @param  array{whole_word?: bool, case_sensitive?: bool}  $options
     *
     * @throws AdminActionException
     */
    private function pattern(string $find, string $replace, array $options): TextPattern
    {
        if (trim($find) === '') {
            throw new AdminActionException('متن پیدا کردن خالی است.');
        }

        if (mb_strlen($find) > self::MAX_TEXT || mb_strlen($replace) > self::MAX_TEXT) {
            throw new AdminActionException('متن پیدا کردن و جایگزین هر کدام حداکثر '.self::MAX_TEXT.' نویسه است.');
        }

        if ($find === $replace) {
            throw new AdminActionException('متن جایگزین با متن پیدا کردن یکی است.');
        }

        return new TextPattern($find, $replace, (bool) ($options['whole_word'] ?? false), (bool) ($options['case_sensitive'] ?? false));
    }

    /**
     * @param  array{scopes?: list<string>}  $options
     * @return list<string>
     *
     * @throws AdminActionException
     */
    private function scopes(array $options): array
    {
        $scopes = array_values(array_intersect(array_keys(ReplaceCatalog::SCOPES), (array) ($options['scopes'] ?? [])));

        if ($scopes === []) {
            throw new AdminActionException('دست‌کم یک محدوده را انتخاب کنید.');
        }

        return $scopes;
    }

    /**
     * @param  Source  $source
     * @return Builder<Model>
     */
    private function query(array $source): Builder
    {
        // رکورد حذف‌شده (سطل زباله) در سایت نیست و ویرایش نمی‌شود
        return $source['model']::query();
    }

    /** @param Source $source */
    private function eachRecord(array $source, callable $callback): void
    {
        $this->query($source)->orderBy('id')->chunkById(200, function ($records) use ($callback): void {
            foreach ($records as $record) {
                $callback($record);
            }
        });
    }

    /**
     * فیلد-زبان‌های یک رکورد که مورد دارند.
     *
     * @param  Source  $source
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: int}> [فیلد، زبان، مقدار، نوع، شمار]
     */
    private function fieldMatches(array $source, Model $record, TextPattern $pattern, bool $slugs): array
    {
        $matches = [];
        foreach (ReplaceCatalog::fieldsOf($source, $slugs) as $field => [, $kind]) {
            foreach (ReplaceCatalog::LOCALES as $locale) {
                $value = ReplaceCatalog::read($record, $field, $locale);
                $count = $pattern->count($value, $kind === 'html');
                if ($count > 0) {
                    $matches[] = [$field, $locale, $value, $kind, $count];
                }
            }
        }

        return $matches;
    }

    /**
     * @param  Source  $source
     * @param  array<string, int>  $excluded
     */
    private function replaceInRecord(TextReplacementRun $run, string $sourceKey, array $source, Model $record, TextPattern $pattern, bool $slugs, array $excluded): void
    {
        $pending = [];
        foreach ($this->fieldMatches($source, $record, $pattern, $slugs) as [$field, $locale, $value, $kind, $count]) {
            $key = ReplaceCatalog::itemKey($sourceKey, $record->getKey(), $field, $locale);
            if (isset($excluded[$key])) {
                continue;
            }

            $new = $kind === 'slug' ? $this->newSlug($source, $record, $locale, $pattern->apply($value, false)) : $pattern->apply($value, $kind === 'html');
            if ($new === '' || $new === $value) {
                continue;
            }

            ReplaceCatalog::write($record, $field, $locale, $new);
            $pending[] = [$key, $field, $locale, $value, $kind, $count];
        }

        if ($pending === []) {
            return;
        }

        try {
            $record->save();
        } catch (Throwable $exception) {
            // یک رکورد مشکل‌دار (مثلاً خبر منتشرشده‌ی قدیمی بدون تصویر) کل اجرا را متوقف نمی‌کند
            report($exception);

            return;
        }

        foreach ($pending as [$key, $field, $locale, $before, $kind, $count]) {
            // مقدار واقعی ذخیره‌شده (بعد از پاک‌سازی مدل) برای مقایسه‌ی هنگام برگرداندن
            $this->recordChange($run, $key, $before, ReplaceCatalog::read($record, $field, $locale), $count);
            if ($kind === 'slug') {
                $this->redirectSlug($source, $record, $locale, $before, ReplaceCatalog::read($record, $field, $locale));
            }
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: int}> [کلید تنظیم، زبان، مقدار، شمار]
     */
    private function settingMatches(TextPattern $pattern): array
    {
        $matches = [];
        foreach (array_keys(ReplaceCatalog::SETTINGS) as $key) {
            $value = $this->settings->get($key);
            foreach (ReplaceCatalog::LOCALES as $locale) {
                $text = is_array($value) ? (string) ($value[$locale] ?? '') : '';
                $count = $pattern->count($text, false);
                if ($count > 0) {
                    $matches[] = [$key, $locale, $text, $count];
                }
            }
        }

        return $matches;
    }

    /** @param array<string, int> $excluded */
    private function replaceInSettings(TextReplacementRun $run, TextPattern $pattern, array $excluded): void
    {
        foreach ($this->settingMatches($pattern) as [$key, $locale, $text, $count]) {
            $itemKey = ReplaceCatalog::itemKey('settings', $key, 'value', $locale);
            $new = $pattern->apply($text, false);
            // سقف طول همان فرم تنظیمات؛ متن بلندتر ذخیره نمی‌شود
            if (isset($excluded[$itemKey]) || $new === $text || mb_strlen($new) > ReplaceCatalog::SETTINGS[$key][1] || ($key === 'site_name' && trim($new) === '')) {
                continue;
            }

            $value = (array) $this->settings->get($key);
            $value[$locale] = $new;
            $this->settings->set($key, $value);
            $this->recordChange($run, $itemKey, $text, $new, $count);
        }
    }

    private function recordChange(TextReplacementRun $run, string $key, string $before, string $after, int $count): void
    {
        TextReplacementChange::query()->create(['run_id' => $run->id, 'item_key' => $key, 'before' => $before, 'after' => $after, 'occurrences' => $count]);
        $run->changed++;
        $run->occurrences += $count;
    }

    private function tick(TextReplacementRun $run, bool $force = false): void
    {
        $run->processed++;
        // نوار پیشرفت هر چند رکورد یک بار تازه می‌شود، نه با هر رکورد
        if ($force || $run->processed % 25 === 0) {
            $run->save();
        }
    }

    /**
     * نامک تازه: همان قاعده‌ی ساخت نامک و یکتا در همان زبان.
     *
     * @param  Source  $source
     */
    private function newSlug(array $source, Model $record, string $locale, string $text): string
    {
        $slug = $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
        $column = $locale === 'en' ? 'slug_en' : 'slug_fa';
        // رکورد حذف‌شده هم نامکش را نگه می‌دارد (بازگردانی از سطل زباله نباید به نامک تکراری بخورد)
        $query = fn (): Builder => $source['model']::query()->withoutGlobalScope(SoftDeletingScope::class);

        return Slug::unique($slug, fn (string $candidate): bool => $query()->where($column, $candidate)->whereKeyNot($record->getKey())->exists());
    }

    /**
     * ریدایرکت ۳۰۱ آدرس قدیمی. خبر را observer خودش (برای خبر منتشرشده) انجام می‌دهد؛ صفحه و دسته اینجا،
     * فقط وقتی در سایت دیده می‌شوند.
     *
     * @param  Source  $source
     */
    private function redirectSlug(array $source, Model $record, string $locale, string $old, string $new): void
    {
        if (! isset($source['path']) || $record instanceof News || ! (bool) $record->getAttribute('is_active')) {
            return;
        }

        $prefix = ($locale === 'en' ? '/en/' : '/').$source['path'].'/';
        $this->redirects->handlePathChange($prefix.$old, $prefix.$new);
    }

    /**
     * @param  list<array{0: array{source: string, id: string, field: string, locale: string}, 1: TextReplacementChange}>  $changes
     * @param  array{reverted: int, skipped: int}  $result
     */
    private function revertRecord(array $changes, array &$result): void
    {
        $sourceKey = $changes[0][0]['source'];

        if ($sourceKey === 'settings') {
            foreach ($changes as [$parsed, $change]) {
                $value = (array) $this->settings->get($parsed['id']);
                if ((string) ($value[$parsed['locale']] ?? '') !== $change->after) {
                    $result['skipped']++;

                    continue;
                }
                $value[$parsed['locale']] = $change->before;
                $this->settings->set($parsed['id'], $value);
                $change->forceFill(['reverted' => true])->save();
                $result['reverted']++;
            }

            return;
        }

        $source = ReplaceCatalog::SOURCES[$sourceKey] ?? null;
        $record = $source !== null ? $source['model']::query()->find($changes[0][0]['id']) : null;
        if ($source === null || $record === null) {
            $result['skipped'] += count($changes);

            return;
        }

        $done = [];
        foreach ($changes as [$parsed, $change]) {
            $current = ReplaceCatalog::read($record, $parsed['field'], $parsed['locale']);
            if ($current !== $change->after) {
                $result['skipped']++;

                continue;
            }
            ReplaceCatalog::write($record, $parsed['field'], $parsed['locale'], $change->before);
            $done[] = [$parsed, $change, $current];
        }

        if ($done === []) {
            return;
        }

        $record->save();
        foreach ($done as [$parsed, $change, $current]) {
            if (($source['fields'][$parsed['field']][1] ?? null) === 'slug') {
                $this->redirectSlug($source, $record, $parsed['locale'], $current, $change->before);
            }
            $change->forceFill(['reverted' => true])->save();
            $result['reverted']++;
        }
    }

    /** بعد از اجرا یا برگرداندن: کش صفحه و همه‌ی گروه‌های کش سایت (فهرست‌ها، نقشه‌ی سایت، منو، فید) تازه می‌شود */
    private function refreshSite(): void
    {
        $this->siteCache->forgetAll();
        PageCache::flush();
    }
}
