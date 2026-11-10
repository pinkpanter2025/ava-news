<?php

namespace App\Services\News\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ستون‌های فایل اکسل ایمپورت اخبار و ساخت فایل نمونه.
 * نام ستون‌ها انگلیسی و ثابت است تا فایل بین ابزارها جابه‌جا شود؛ ترتیب ستون‌ها مهم نیست و فقط سربرگ خوانده می‌شود.
 */
final class NewsImportTemplate
{
    /** @var list<string> */
    public const COLUMNS = [
        'kicker_fa', 'title_fa', 'lead_fa', 'body_fa', 'category', 'tags', 'type', 'published_at', 'is_breaking',
        'kicker_en', 'title_en', 'lead_en', 'body_en',
    ];

    /** ستون‌هایی که بدون آن‌ها ردیف معنا ندارد (سربرگ آن‌ها باید در فایل باشد) */
    public const REQUIRED_COLUMNS = ['title_fa', 'body_fa', 'category'];

    /** نام فایل نمونه */
    public const FILE_NAME = 'news-import-sample.xlsx';

    /**
     * ردیف نمونه؛ تاریخ شمسی «سال/ماه/روز ساعت:دقیقه» است.
     *
     * @return list<string>
     */
    public static function sampleRow(): array
    {
        return [
            'گزارش ویژه',
            'تیتر نمونه خبر',
            'لید کوتاه خبر',
            '<p>متن کامل خبر. تگ‌های ساده HTML مجاز است.</p>',
            'siasat',
            'اقتصاد، بورس',
            'text',
            '1405/08/12 14:30',
            '0',
            'Special report',
            'Sample news title',
            'Short lead',
            '<p>English body.</p>',
        ];
    }

    /** دانلود فایل نمونه (استریم؛ چیزی روی دیسک نوشته نمی‌شود) */
    public static function download(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(self::COLUMNS));
            $writer->addRow(Row::fromValues(self::sampleRow()));
            $writer->close();
        }, self::FILE_NAME, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
