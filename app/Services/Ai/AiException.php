<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * خطای قابل‌نمایش در ارتباط با ارائه‌دهنده‌ی هوش مصنوعی.
 * پیام فارسی است و هرگز کلید API یا متن کامل پاسخ ارائه‌دهنده را ندارد (مستقیم به دبیر و لاگ می‌رود).
 */
class AiException extends RuntimeException {}
