<?php

namespace App\Services\Newsletter;

use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActionException;
use App\Support\PersianFormat;
use App\Support\SpreadsheetSafe;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * خروجی CSV و اکسل (xlsx) فهرست مشترکین.
 *
 * چرا استریم و chunk: فهرست می‌تواند صدها هزار ردیف باشد؛ هر بار ۱۰۰۰ ردیف خوانده و همان لحظه نوشته می‌شود
 * و حافظه ثابت می‌ماند. چرا openspout: ساده و کم‌حجم است، xlsx را مستقیم استریم می‌کند و جدول exports/job لازم ندارد.
 * خروجی داده شخصی است: فقط با دسترسی newsletter.export و هر بار در لاگ فعالیت ثبت می‌شود (بدون ایمیل‌ها).
 */
class NewsletterExporter
{
    public const FORMAT_CSV = 'csv';

    public const FORMAT_XLSX = 'xlsx';

    /** تعداد ردیف در هر بار خواندن از دیتابیس */
    private const CHUNK_SIZE = 1000;

    /** سرستون‌ها */
    private const HEADERS = ['ایمیل', 'وضعیت', 'تاریخ تأیید', 'تاریخ لغو اشتراک', 'تاریخ ثبت'];

    /**
     * @param  Builder<NewsletterSubscriber>  $query  فهرست (مثلاً با فیلترهای فعلی جدول)
     *
     * @throws AdminActionException
     */
    public function download(Builder $query, string $format, User $actor): StreamedResponse
    {
        if (! Gate::forUser($actor)->allows('export', NewsletterSubscriber::class)) {
            throw new AdminActionException('شما اجازه گرفتن خروجی مشترکین را ندارید.');
        }
        if (! in_array($format, [self::FORMAT_CSV, self::FORMAT_XLSX], true)) {
            throw new AdminActionException('قالب خروجی نامعتبر است.');
        }

        $rows = $query->clone()->reorder()->count();

        activity(NewsletterService::LOG_NAME)
            ->causedBy($actor)
            ->event('exported')
            ->withProperties(['format' => $format, 'rows' => $rows])
            ->log('خروجی گرفتن از مشترکین خبرنامه');

        $filename = 'newsletter-subscribers-'.now()->format('Ymd-His').'.'.$format;

        return $format === self::FORMAT_CSV
            ? $this->csvResponse($query, $filename)
            : $this->xlsxResponse($query, $filename);
    }

    /**
     * ردیف‌ها (بدون سرستون) به‌صورت generator؛ هر سلول در برابر فرمول‌نویسی امن شده است.
     *
     * @param  Builder<NewsletterSubscriber>  $query
     * @return Generator<int, list<mixed>>
     */
    public function rows(Builder $query): Generator
    {
        $subscribers = $query->clone()
            ->reorder()
            ->select(['id', 'email', 'confirmed_at', 'unsubscribed_at', 'created_at'])
            ->lazyById(self::CHUNK_SIZE);

        foreach ($subscribers as $subscriber) {
            yield SpreadsheetSafe::row([
                $subscriber->email,
                $subscriber->statusLabel(),
                $subscriber->confirmed_at === null ? '' : PersianFormat::dateTime($subscriber->confirmed_at),
                $subscriber->unsubscribed_at === null ? '' : PersianFormat::dateTime($subscriber->unsubscribed_at),
                PersianFormat::dateTime($subscriber->created_at),
            ]);
        }
    }

    /**
     * @param  Builder<NewsletterSubscriber>  $query
     */
    private function csvResponse(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // BOM تا Excel فارسی را درست (UTF-8) باز کند
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::HEADERS, ',', '"', '');

            foreach ($this->rows($query) as $row) {
                fputcsv($out, $row, ',', '"', '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  Builder<NewsletterSubscriber>  $query
     */
    private function xlsxResponse(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query): void {
            $writer = new XlsxWriter;
            // خروجی مستقیم به پاسخ HTTP؛ فایل موقت xlsx فقط برای ساخت zip در پوشه‌ی temp سیستم ساخته می‌شود
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(self::HEADERS));

            foreach ($this->rows($query) as $row) {
                $writer->addRow(Row::fromValues($row));
            }

            $writer->close();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
