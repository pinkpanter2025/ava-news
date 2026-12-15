<?php

namespace App\Services\Redirects;

use App\Models\News;
use App\Models\Redirect;
use App\Models\User;
use App\Services\AdminActionException;
use App\Support\RedirectPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ساخت و ویرایش ریدایرکت با اعتبارسنجی کامل (مسیر، مقصد، حلقه) و ساخت خودکار ریدایرکت ۳۰۱ هنگام تغییر نامک خبر.
 *
 * چرا اعتبارسنجی اینجا و نه فقط در فرم: ریدایرکت از چند مسیر ساخته می‌شود (فرم، «ساخت ریدایرکت» از لیست ۴۰۴،
 * تغییر نامک خبر) و همه باید یک قاعده داشته باشند. حلقه‌ی ریدایرکت سایت را از دسترس خارج می‌کند.
 */
class RedirectService
{
    /** کدهای مجاز */
    public const STATUS_CODES = [301, 302];

    /** حداکثر طول زنجیره‌ی ریدایرکت (A→B→C...) هنگام بررسی حلقه و ساخت */
    public const MAX_CHAIN = 5;

    /** سقف طول آدرس مقصد */
    public const MAX_TARGET_LENGTH = 2000;

    /** نام لاگ فعالیت */
    public const LOG_NAME = 'redirects';

    /**
     * ساخت ریدایرکت دستی.
     *
     * @throws AdminActionException
     */
    public function create(string $from, string $to, int $status, User $actor): Redirect
    {
        if (! Gate::forUser($actor)->allows('create', Redirect::class)) {
            throw new AdminActionException('شما اجازه ساخت ریدایرکت را ندارید.');
        }

        [$fromPath, $target] = $this->validated($from, $to, $status, null);

        $redirect = Redirect::create(['from_path' => $fromPath, 'to_path' => $target, 'status_code' => $status]);

        $this->log($redirect, $actor, 'created', 'ساخت ریدایرکت');

        return $redirect;
    }

    /**
     * ویرایش ریدایرکت.
     *
     * @throws AdminActionException
     */
    public function update(Redirect $redirect, string $from, string $to, int $status, User $actor): Redirect
    {
        if (! Gate::forUser($actor)->allows('update', $redirect)) {
            throw new AdminActionException('شما اجازه ویرایش ریدایرکت را ندارید.');
        }

        [$fromPath, $target] = $this->validated($from, $to, $status, (int) $redirect->getKey());

        $redirect->fill(['from_path' => $fromPath, 'to_path' => $target, 'status_code' => $status])->save();

        $this->log($redirect, $actor, 'updated', 'ویرایش ریدایرکت');

        return $redirect;
    }

    /**
     * ریدایرکت ۳۰۱ خودکار هنگام تغییر نامک خبر منتشرشده (آدرس /news/{id}/{slug}).
     *
     * قواعد:
     * - ریدایرکت‌هایی که قبلاً به آدرس قدیمی اشاره می‌کردند مستقیم به آدرس تازه می‌روند (زنجیره نمی‌شود).
     * - اگر آدرس تازه قبلاً «مبدأ» یک ریدایرکت بوده (نامک به مقدار قبلی برگشته)، آن ریدایرکت حذف می‌شود، وگرنه خبر زنده
     *   پشت یک ریدایرکت پنهان می‌ماند و حلقه می‌ساخت.
     * - خودِ ساخت از قواعد دستی عبور نمی‌کند (آدرس سیستمی است) ولی حلقه را با همین منطق بررسی می‌کند.
     */
    public function handleSlugChange(News $news, string $oldSlug, string $newSlug, string $prefix = ''): ?Redirect
    {
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);

        if ($oldSlug === '' || $newSlug === '' || $oldSlug === $newSlug) {
            return null;
        }

        return $this->handlePathChange($prefix.'/news/'.$news->getKey().'/'.$oldSlug, $prefix.'/news/'.$news->getKey().'/'.$newSlug);
    }

    /**
     * ریدایرکت ۳۰۱ سیستمی از آدرس قدیمی به آدرس تازه‌ی یک صفحه‌ی عمومی (با همان قواعد بالا: بدون زنجیره و بدون حلقه).
     * ابزار «جایگزینی متن» برای نامک صفحه و دسته از همین استفاده می‌کند.
     */
    public function handlePathChange(string $oldPath, string $newPath): ?Redirect
    {
        $from = RedirectPath::normalize($oldPath);
        $to = RedirectPath::normalize($newPath);

        if ($from === $to || ! RedirectPath::isStorable($from) || ! RedirectPath::isStorable($to)) {
            return null;
        }

        return DB::transaction(function () use ($from, $to): Redirect {
            // آدرس تازه دیگر نباید ریدایرکت شود
            Redirect::query()->where('from_path', $to)->delete();

            // زنجیره‌های قبلی را کوتاه می‌کند: هر چه به آدرس قدیمی می‌رفت حالا مستقیم به آدرس تازه می‌رود
            foreach (Redirect::query()->where('to_path', $from)->get() as $earlier) {
                $earlier->to_path = $to;
                $earlier->save();
            }

            $redirect = Redirect::query()->where('from_path', $from)->first();

            if ($redirect === null) {
                return Redirect::create(['from_path' => $from, 'to_path' => $to, 'status_code' => 301]);
            }

            $redirect->fill(['to_path' => $to, 'status_code' => 301])->save();

            return $redirect;
        });
    }

    /**
     * اعتبارسنجی مشترک ورودی دستی؛ مبدأ و مقصد استاندارد برمی‌گردد.
     *
     * @return array{0: string, 1: string}
     *
     * @throws AdminActionException
     */
    public function validated(string $from, string $to, int $status, ?int $ignoreId): array
    {
        if (! in_array($status, self::STATUS_CODES, true)) {
            throw new AdminActionException('کد ریدایرکت فقط ۳۰۱ یا ۳۰۲ است.');
        }

        $fromPath = $this->validatedFrom($from);
        $target = $this->validatedTarget($to);

        $exists = Redirect::query()->where('from_path', $fromPath)->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))->exists();
        if ($exists) {
            throw new AdminActionException('برای این مسیر قبلاً ریدایرکت ساخته شده است.');
        }

        $this->assertNoLoop($fromPath, $target, $ignoreId);

        return [$fromPath, $target];
    }

    /** @throws AdminActionException */
    private function validatedFrom(string $from): string
    {
        $path = RedirectPath::normalize($from);

        if ($path === '/') {
            throw new AdminActionException('مسیر مبدأ نمی‌تواند صفحه‌ی اصلی (/) باشد.');
        }
        if (! RedirectPath::isStorable($path)) {
            throw new AdminActionException('مسیر مبدأ نامعتبر است (حداکثر '.RedirectPath::MAX_LENGTH.' نویسه، بدون نویسه‌ی کنترلی).');
        }
        if (RedirectPath::isReserved($path)) {
            throw new AdminActionException('این مسیر سیستمی است و ریدایرکت نمی‌شود.');
        }

        return $path;
    }

    /**
     * مقصد: مسیر داخلی (با / شروع شود) یا آدرس کامل http/https. هرچیز دیگر (javascript:، data:، //host) رد می‌شود.
     *
     * @throws AdminActionException
     */
    private function validatedTarget(string $to): string
    {
        $to = trim($to);

        if ($to === '' || mb_strlen($to) > self::MAX_TARGET_LENGTH || preg_match('/[\x00-\x20\x7F]/', $to) === 1 || ! mb_check_encoding($to, 'UTF-8')) {
            throw new AdminActionException('آدرس مقصد نامعتبر است.');
        }

        if (str_starts_with($to, '//') || str_contains($to, '\\')) {
            throw new AdminActionException('آدرس مقصد نامعتبر است (آدرس بدون پروتکل پذیرفته نمی‌شود).');
        }

        if (str_starts_with($to, '/')) {
            $path = RedirectPath::normalize($to);
            if (RedirectPath::isReserved($path) && $path !== '/') {
                throw new AdminActionException('مقصد نمی‌تواند مسیر سیستمی باشد.');
            }

            // query مقصد حفظ می‌شود؛ مسیرش استاندارد می‌شود
            $query = str_contains($to, '?') ? '?'.substr($to, (int) strpos($to, '?') + 1) : '';

            return $path.$query;
        }

        $parts = parse_url($to);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ! isset($parts['host']) || filter_var($to, FILTER_VALIDATE_URL) === false) {
            throw new AdminActionException('مقصد باید مسیر داخلی (مثل /news/1/x) یا آدرس کامل http/https باشد.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new AdminActionException('آدرس مقصد نباید نام کاربری یا رمز داشته باشد.');
        }

        return $to;
    }

    /**
     * جلوگیری از حلقه: از مقصد جدید زنجیره‌ی ریدایرکت‌های موجود را دنبال می‌کند؛ اگر به مبدأ جدید برسد (یا خود مقصد همان مبدأ باشد)
     * حلقه است. زنجیره‌ی طولانی‌تر از MAX_CHAIN هم رد می‌شود (هر پرش یک رفت‌وبرگشت مرورگر و ضرر سئو است).
     *
     * @throws AdminActionException
     */
    private function assertNoLoop(string $from, string $target, ?int $ignoreId): void
    {
        if (! str_starts_with($target, '/')) {
            return; // مقصد بیرونی از سایت خارج می‌شود و نمی‌تواند حلقه بسازد
        }

        $current = RedirectPath::normalize($target);
        $visited = [];

        for ($hop = 0; $hop <= self::MAX_CHAIN; $hop++) {
            if ($current === $from) {
                throw new AdminActionException('این ریدایرکت حلقه می‌سازد (مقصد دوباره به همین مسیر برمی‌گردد).');
            }

            if (isset($visited[$current])) {
                throw new AdminActionException('در زنجیره‌ی ریدایرکت‌های مقصد حلقه وجود دارد.');
            }
            $visited[$current] = true;

            $next = Redirect::query()
                ->where('from_path', $current)
                ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                ->value('to_path');

            if (! is_string($next) || ! str_starts_with($next, '/')) {
                return;
            }

            $current = RedirectPath::normalize($next);
        }

        throw new AdminActionException('زنجیره‌ی ریدایرکت بیش از '.self::MAX_CHAIN.' پرش است؛ مقصد را به آدرس نهایی تغییر دهید.');
    }

    private function log(Redirect $redirect, User $actor, string $event, string $description): void
    {
        activity(self::LOG_NAME)
            ->performedOn($redirect)
            ->causedBy($actor)
            ->event($event)
            ->withProperties(['from' => $redirect->from_path, 'to' => $redirect->to_path, 'status' => $redirect->status_code])
            ->log($description);
    }
}
