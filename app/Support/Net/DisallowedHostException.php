<?php

namespace App\Support\Net;

/** میزبان در فهرست مجاز این درخواست نیست (مثلاً ریدایرکت به دامنه‌ی دیگر)؛ برخلاف خطای DNS گذرا نیست و تکرار نمی‌شود */
class DisallowedHostException extends UnsafeUrlException {}
