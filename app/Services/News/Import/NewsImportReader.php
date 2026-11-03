<?php

namespace App\Services\News\Import;

use DateTimeInterface;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * خواندن فایل اکسل ایمپورت اخبار (فقط برگه اول).
 *
 * چرا همه ردیف‌ها یک‌جا: سقف ۵۰۰ ردیف است و پیش از ورود هر ردیف باید کل فایل (سربرگ و تعداد) سنجیده شود.
 * ردیف کاملاً خالی نادیده گرفته می‌شود ولی شماره ردیف واقعی اکسل برای گزارش خطا حفظ می‌شود.
 */
class NewsImportReader
{
    /** سقف تعداد ردیف داده در هر فایل */
    public const MAX_ROWS = 500;

    /** سقف خواندن ردیف خالی/پرت؛ فایل با میلیون‌ها ردیف خالی نباید پردازش را معطل کند */
    private const MAX_SCANNED_ROWS = 5000;

    /**
     * @return list<array{row: int, values: array<string, string|DateTimeInterface|null>}>
     *
     * @throws ImportFileException
     */
    public function read(string $absolutePath): array
    {
        $reader = new Reader;

        try {
            $reader->open($absolutePath);
        } catch (Throwable) {
            throw new ImportFileException('فایل اکسل (xlsx) معتبر نیست یا خوانده نمی‌شود.');
        }

        try {
            return $this->readFirstSheet($reader);
        } catch (ImportFileException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new ImportFileException('فایل اکسل خراب است و خوانده نمی‌شود.');
        } finally {
            $reader->close();
        }
    }

    /**
     * @return list<array{row: int, values: array<string, string|DateTimeInterface|null>}>
     *
     * @throws ImportFileException
     */
    private function readFirstSheet(Reader $reader): array
    {
        $headers = null;
        $rows = [];
        $number = 0;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $number++;
                if ($number > self::MAX_SCANNED_ROWS) {
                    throw new ImportFileException('فایل بیش از حد بزرگ است؛ حداکثر '.self::MAX_ROWS.' ردیف مجاز است.');
                }

                $cells = $row->toArray();

                if ($headers === null) {
                    $headers = $this->parseHeaders($cells);

                    continue;
                }

                $values = [];
                foreach ($headers as $index => $name) {
                    $values[$name] = $this->normalizeCell($cells[$index] ?? null);
                }

                if ($this->isBlank($values)) {
                    continue;
                }

                $rows[] = ['row' => $number, 'values' => $values];

                if (count($rows) > self::MAX_ROWS) {
                    throw new ImportFileException('حداکثر '.self::MAX_ROWS.' ردیف در هر فایل مجاز است.');
                }
            }

            // فقط برگه اول
            break;
        }

        if ($headers === null) {
            throw new ImportFileException('فایل خالی است.');
        }

        if ($rows === []) {
            throw new ImportFileException('فایل هیچ ردیف داده‌ای ندارد.');
        }

        return $rows;
    }

    /**
     * سربرگ‌ها: ستون ناشناخته نادیده گرفته می‌شود، ستون الزامی گم‌شده فایل را رد می‌کند.
     *
     * @param  array<array-key, mixed>  $cells
     * @return array<int, string> شماره ستون => نام ستون شناخته‌شده
     *
     * @throws ImportFileException
     */
    private function parseHeaders(array $cells): array
    {
        $known = [];
        foreach ($cells as $index => $cell) {
            $name = strtolower(trim((string) (is_scalar($cell) ? $cell : '')));

            if (in_array($name, NewsImportTemplate::COLUMNS, true) && ! in_array($name, $known, true)) {
                $known[(int) $index] = $name;
            }
        }

        $missing = array_diff(NewsImportTemplate::REQUIRED_COLUMNS, $known);
        if ($missing !== []) {
            throw new ImportFileException('ستون‌های الزامی در ردیف اول فایل نیست: '.implode('، ', $missing));
        }

        return $known;
    }

    /** تاریخ اکسل را نگه می‌دارد؛ بقیه به رشته‌ی تمیز تبدیل می‌شود (عدد ۱.۰ ← «1») */
    private function normalizeCell(mixed $value): string|DateTimeInterface|null
    {
        if ($value instanceof DateTimeInterface) {
            return $value;
        }

        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /** @param  array<string, string|DateTimeInterface|null>  $values */
    private function isBlank(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null) {
                return false;
            }
        }

        return true;
    }
}
