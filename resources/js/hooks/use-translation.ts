import { usePage } from '@inertiajs/react';
import { en } from '@/lang/en';
import { fa, type LangKey } from '@/lang/fa';

/** ترجمه‌ی متن‌های رابط بر اساس زبان فعلی سایت؛ {name} مانند جاگذار ساده پر می‌شود */
export function useTranslation() {
    const { site } = usePage().props;
    const dictionary: Record<LangKey, string> = site.locale === 'en' ? en : fa;

    const t = (key: LangKey, params: Record<string, string> = {}): string =>
        Object.entries(params).reduce(
            (text, [name, value]) => text.replace(`{${name}}`, value),
            dictionary[key],
        );

    return { t, locale: site.locale, dir: site.dir };
}
