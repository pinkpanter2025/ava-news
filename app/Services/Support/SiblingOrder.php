<?php

namespace App\Services\Support;

use App\Services\AdminActionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * جابه‌جایی ترتیب فقط در محدوده‌ی «هم‌والد» (دسته‌ها و آیتم‌های منو).
 *
 * چرا جدا از reorder سراسری Filament: آن، آرایه‌ی شناسه‌ها را از مرورگر می‌گیرد و شماره‌ها را روی هر شناسه‌ای می‌نویسد؛
 * درخواست دستکاری‌شده یا فهرست فیلترشده ترتیب والدها و فرزندان را به‌هم می‌ریزد. اینجا فقط دو چیز از کاربر می‌آید
 * (کدام رکورد، بالا یا پایین) و ترتیب جدید روی «همه‌ی هم‌والدها» محاسبه می‌شود؛ شناسه‌ی غیرهم‌والد رد می‌شود.
 * هر رکورد جدا با save() ذخیره می‌شود تا observer و کش سایت اجرا شوند.
 */
final class SiblingOrder
{
    public const UP = 'up';

    public const DOWN = 'down';

    /**
     * یک رکورد را یک جا بالا یا پایین می‌برد (جابه‌جایی با هم‌والد مجاور).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings  همه هم‌والدها (شامل خود رکورد) بدون ترتیب
     * @return bool false اگر رکورد از قبل اول/آخر است
     *
     * @throws AdminActionException
     */
    public static function move(Builder $siblings, Model $record, string $direction, string $column = 'sort_order'): bool
    {
        if (! in_array($direction, [self::UP, self::DOWN], true)) {
            throw new AdminActionException('جهت جابه‌جایی نامعتبر است.');
        }

        $ids = self::currentOrder($siblings, $column);
        $index = array_search((int) $record->getKey(), $ids, true);

        if ($index === false) {
            throw new AdminActionException('این مورد در این گروه نیست و جابه‌جا نمی‌شود.');
        }

        $target = $direction === self::UP ? $index - 1 : $index + 1;
        if (! array_key_exists($target, $ids)) {
            return false;
        }

        [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
        self::apply($siblings, array_values($ids), $column);

        return true;
    }

    /**
     * ترتیب کامل جدید را اعمال می‌کند؛ فهرست باید دقیقاً همه‌ی هم‌والدها باشد (نه کمتر، نه بیشتر، بدون تکرار).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings  همه هم‌والدها
     * @param  list<int|string>  $orderedIds  ترتیب دلخواه (ورودی غیرقابل‌اعتماد)
     *
     * @throws AdminActionException اگر شناسه‌ای هم‌والد نباشد
     */
    public static function apply(Builder $siblings, array $orderedIds, string $column = 'sort_order'): void
    {
        $ids = array_map('intval', $orderedIds);
        $current = $siblings->clone()->get();
        $byId = $current->keyBy(fn (Model $model): int => (int) $model->getKey());

        $isExactSet = count($ids) === count(array_unique($ids))
            && count($ids) === $byId->count()
            && array_diff($ids, $byId->keys()->all()) === [];

        if (! $isExactSet) {
            throw new AdminActionException('ترتیب ارسالی نامعتبر است؛ فقط موردهای هم‌والد را می‌توان با هم جابه‌جا کرد.');
        }

        foreach ($ids as $position => $id) {
            $model = $byId[$id];

            if ((int) $model->getAttribute($column) !== $position + 1) {
                $model->setAttribute($column, $position + 1);
                $model->save();
            }
        }
    }

    /**
     * شناسه‌ی هم‌والدها به ترتیب فعلی (برای تساوی شماره‌ها، شناسه ملاک است تا ترتیب پایدار بماند).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings
     * @return list<int>
     */
    private static function currentOrder(Builder $siblings, string $column): array
    {
        return array_values($siblings->clone()
            ->reorder()
            ->orderBy($column)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
