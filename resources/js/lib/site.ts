import type { LocalizedText } from '@/types';

/** متن دوزبانه‌ی تنظیمات را برای زبان فعلی برمی‌گرداند؛ اگر خالی بود به فارسی برمی‌گردد */
export function pickText(
    text: LocalizedText | string | undefined,
    locale: 'fa' | 'en',
): string {
    if (typeof text === 'string') {
        return text;
    }

    return (text?.[locale] || text?.fa || '').trim();
}

/** پیشوند مسیر برای زبان فعلی ('' برای فارسی و '/en' برای انگلیسی) */
export function localePrefix(locale: 'fa' | 'en'): string {
    return locale === 'en' ? '/en' : '';
}
