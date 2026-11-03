<?php

namespace App\Support\Net;

use RuntimeException;

/** آدرس برای درخواست بیرونی مجاز نیست (SSRF، پروتکل، پورت)؛ پیام فارسی است و به کاربر نشان داده می‌شود */
class UnsafeUrlException extends RuntimeException {}
