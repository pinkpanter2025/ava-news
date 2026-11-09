<?php

namespace App\Rules;

use App\Support\Security\StaffPasswordPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** رمز رایج یا قابل حدس (فهرست رمزهای رایج، تکرار یک نویسه، تنوع کم) پذیرفته نمی‌شود */
class NotWeakPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && StaffPasswordPolicy::isWeak($value)) {
            $fail(StaffPasswordPolicy::MESSAGE);
        }
    }
}
