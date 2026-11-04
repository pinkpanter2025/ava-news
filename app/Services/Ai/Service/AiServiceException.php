<?php

namespace App\Services\Ai\Service;

use RuntimeException;

/** خطای ارتباط با سرویس هوش مصنوعی؛ پیام فارسی و بدون کلید مشترک یا آدرس داخلی */
class AiServiceException extends RuntimeException {}
