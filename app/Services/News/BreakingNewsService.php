<?php

namespace App\Services\News;

use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\AdminActionException;
use App\Services\SettingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * مدیریت خبر فوری: تمدید، پایان فوری و ساعت پیش‌فرض.
 *
 * هر خبر جدا با save() ذخیره می‌شود (نه update گروهی) تا observer (تاریخچه، کش سایت) و لاگ فعالیت اجرا شوند.
 * چرا قفل ردیف: دو دبیر هم‌زمان تمدید بزنند، هر دو باید روی مهلت تازه جمع شوند، نه روی مقدار قدیمی.
 */
class BreakingNewsService
{
    public const MIN_HOURS = 1;

    public const MAX_HOURS = 72;

    public const DEFAULT_HOURS = 6;

    public function __construct(private readonly SettingService $settings) {}

    /** مدت فوری بودن (ساعت) از تنظیمات؛ مقدار نامعتبر به پیش‌فرض برمی‌گردد */
    public function hours(): int
    {
        $hours = $this->settings->get('breaking_hours', self::DEFAULT_HOURS);

        return is_numeric($hours) && (int) $hours >= self::MIN_HOURS && (int) $hours <= self::MAX_HOURS
            ? (int) $hours
            : self::DEFAULT_HOURS;
    }

    /**
     * ذخیره ساعت فوری از طریق سرویس تنظیمات (مدل Setting → پاک شدن کش تنظیمات و کش سایت).
     *
     * @throws AdminActionException
     */
    public function setHours(int $hours, User $actor): void
    {
        if (! $this->canManage($actor)) {
            throw new AdminActionException('شما اجازه تغییر این تنظیم را ندارید.');
        }

        if ($hours < self::MIN_HOURS || $hours > self::MAX_HOURS) {
            throw new AdminActionException('ساعت خبر فوری باید بین '.self::MIN_HOURS.' تا '.self::MAX_HOURS.' باشد.');
        }

        $old = $this->hours();
        $this->settings->set('breaking_hours', $hours);

        activity('settings')
            ->causedBy($actor)
            ->event('updated')
            ->withProperties(['key' => 'breaking_hours', 'old' => $old, 'new' => $hours])
            ->log('تغییر ساعت خبر فوری');
    }

    /**
     * تمدید: مهلت جدید = «دیرتر از اکنون و مهلت فعلی» + ساعت تنظیم‌شده.
     * چرا از مهلت فعلی (نه از اکنون): تمدید زودهنگام زمان باقی‌مانده را از بین نمی‌برد؛ مهلت منقضی از اکنون شروع می‌شود.
     *
     * @throws AdminActionException
     */
    public function extend(News $news, User $actor): News
    {
        return $this->mutate($news, $actor, function (News $fresh): void {
            if (! $fresh->is_breaking) {
                throw new AdminActionException('این خبر فوری نیست.');
            }

            $base = $fresh->breaking_until !== null && $fresh->breaking_until->isFuture() ? $fresh->breaking_until : now();
            $fresh->breaking_until = $base->addHours($this->hours());
        });
    }

    /**
     * پایان فوری: فوری بودن خاموش و مهلت پاک می‌شود (observer مهلت را null می‌کند).
     *
     * @throws AdminActionException
     */
    public function end(News $news, User $actor): News
    {
        return $this->mutate($news, $actor, function (News $fresh): void {
            if (! $fresh->is_breaking) {
                throw new AdminActionException('این خبر فوری نیست.');
            }

            $fresh->is_breaking = false;
            $fresh->breaking_until = null;
        });
    }

    /** دبیر به بالا */
    public function canManage(User $user): bool
    {
        return NewsPolicy::managesAll($user);
    }

    /**
     * خبر را قفل و تازه می‌خواند، تغییر را اعمال و با save() ذخیره می‌کند.
     * (ردیف جدول فقط ستون‌های سبک دارد؛ ذخیره‌ی مدل ناقص نسخه تاریخچه خالی می‌ساخت.)
     *
     * @param  \Closure(News): void  $change
     *
     * @throws AdminActionException
     */
    private function mutate(News $news, User $actor, \Closure $change): News
    {
        if (! Gate::forUser($actor)->allows('manageBreaking', $news)) {
            throw new AdminActionException('شما اجازه مدیریت خبر فوری را ندارید.');
        }

        return DB::transaction(function () use ($news, $change): News {
            $fresh = News::query()->whereKey($news->getKey())->lockForUpdate()->firstOrFail();

            $change($fresh);
            $fresh->save();

            return $fresh;
        });
    }
}
