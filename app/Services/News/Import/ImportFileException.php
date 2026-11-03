<?php

namespace App\Services\News\Import;

use RuntimeException;

/** فایل اکسل قابل پذیرش نیست (خراب، سربرگ ناقص، بیش از سقف ردیف)؛ پیام برای نمایش به دبیر است */
class ImportFileException extends RuntimeException {}
