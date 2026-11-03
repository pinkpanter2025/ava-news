<?php

namespace App\Services\News\Import;

use RuntimeException;

/** خطای قابل‌گزارش یک ردیف اکسل؛ پیام فارسی است و مستقیم به دبیر نشان داده می‌شود */
class RowImportException extends RuntimeException {}
