<?php

namespace App\Services;

use RuntimeException;

/**
 * خطای قابل نمایش به کاربر پنل (دسته، برچسب، اسلایدر، خبر فوری، بازگردانی نسخه).
 * پیام همیشه فارسی و بدون جزئیات فنی است و مستقیم در اعلان پنل نمایش داده می‌شود؛
 * خطای برنامه‌نویسی از این کلاس استفاده نمی‌کند تا هرگز پنهان نشود.
 */
class AdminActionException extends RuntimeException {}
