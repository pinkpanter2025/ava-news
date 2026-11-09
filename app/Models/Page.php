<?php

namespace App\Models;

use App\Models\Concerns\SanitizesTranslations;
use App\Observers\PageObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * صفحه ثابت سایت
 *
 * @property int $id
 * @property bool $is_active
 */
#[Fillable(['title', 'body', 'slug', 'seo_title', 'seo_description', 'is_active', 'show_contact_form'])]
#[ObservedBy(PageObserver::class)]
class Page extends Model
{
    use SanitizesTranslations, SoftDeletes;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title', 'body', 'slug', 'seo_title', 'seo_description'];

    /** متن صفحه با همان لیست سفید متن خبر پاک‌سازی می‌شود */
    protected function htmlTranslatableFields(): array
    {
        return ['body'];
    }

    /** عنوان و متای سئو متن ساده‌اند و هر تگی از آن‌ها حذف می‌شود */
    protected function plainTextTranslatableFields(): array
    {
        return ['title', 'seo_title', 'seo_description'];
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'show_contact_form' => 'boolean',
        ];
    }
}
