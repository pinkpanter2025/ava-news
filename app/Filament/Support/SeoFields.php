<?php

namespace App\Filament\Support;

use App\Support\PersianFormat;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;

/**
 * فیلدهای عنوان و توضیح سئو با شمارنده نویسه (مشترک اخبار و صفحات).
 * طول توصیه‌شده «توصیه» است، نه الزام؛ فقط از سقف ستون بیشتر نمی‌شود.
 */
final class SeoFields
{
    /** طول توصیه‌شده عنوان و توضیح سئو (نویسه) */
    public const TITLE_RECOMMENDED = 60;

    public const DESCRIPTION_RECOMMENDED = 160;

    /**
     * @return list<TextInput|Textarea>
     */
    public static function make(string $locale): array
    {
        $dir = $locale === 'fa' ? 'rtl' : 'ltr';

        return [
            TextInput::make("seo_title.{$locale}")
                ->label('عنوان سئو')
                ->maxLength(255)
                ->live(debounce: 500)
                ->helperText(fn (Get $get): string => self::counterText((string) $get("seo_title.{$locale}"), self::TITLE_RECOMMENDED))
                ->extraInputAttributes(['dir' => $dir]),
            Textarea::make("seo_description.{$locale}")
                ->label('توضیح سئو')
                ->rows(3)
                ->maxLength(500)
                ->live(debounce: 500)
                ->helperText(fn (Get $get): string => self::counterText((string) $get("seo_description.{$locale}"), self::DESCRIPTION_RECOMMENDED))
                ->extraInputAttributes(['dir' => $dir]),
        ];
    }

    /** شمارنده نویسه: توصیه است، نه الزام */
    public static function counterText(string $value, int $recommended): string
    {
        $length = mb_strlen($value);
        $text = PersianFormat::number($length).' از '.PersianFormat::number($recommended).' نویسه توصیه‌شده';

        return $length > $recommended ? $text.' (بیشتر از حد توصیه‌شده)' : $text;
    }
}
