<?php

namespace App\Services\Import\OldSite;

use RuntimeException;

/** خطای گذرای سایت قبلی (۴۲۹، ۵xx، قطع اتصال): کار بعداً با فاصله دوباره امتحان می‌شود */
class RetryableFetchException extends RuntimeException {}
