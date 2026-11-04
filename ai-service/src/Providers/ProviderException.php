<?php

declare(strict_types=1);

namespace AvaAi\Providers;

use RuntimeException;

/** خطای ارائه‌دهنده؛ پیام هرگز شامل کلید API یا هدرهای احراز هویت نیست */
final class ProviderException extends RuntimeException {}
