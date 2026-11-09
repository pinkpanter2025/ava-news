import { Link, usePage } from '@inertiajs/react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix, pickText } from '@/lib/site';

/** میله‌های موج صدا (نشانه‌ی پیش‌فرض لوگو)؛ ارتفاع‌ها از طرح مرجع */
const BAR_HEIGHTS = [16, 30, 44, 26, 13];

/** کلمه‌ی آخر نام سایت با رنگ نارنجی برند (مثل «آوا نیوز») */
function LogoName({ name }: { name: string }) {
    const words = name.split(' ');
    if (words.length < 2) {
        return <>{name}</>;
    }

    return (
        <>
            {words.slice(0, -1).join(' ')} <b>{words[words.length - 1]}</b>
        </>
    );
}

/**
 * لوگوی سایت: تصویر تنظیمات (روشن/تیره) یا لوگوی متنیِ پیش‌فرض.
 * onDark=true برای زمینه‌ی سرمه‌ای فوتر است: فقط لوگوی تیره یا نسخه‌ی متنی استفاده می‌شود.
 */
export function SiteLogo({ onDark = false }: { onDark?: boolean }) {
    const { t, locale } = useTranslation();
    const { settings } = usePage().props;
    const name =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');
    const light = onDark ? '' : (settings.logo_light ?? '');
    const dark = settings.logo_dark ?? '';
    const href = localePrefix(locale) || '/';
    const hasImage = light !== '' || dark !== '';

    return (
        <Link href={href} className="s-logo" aria-label={t('header.home')}>
            {hasImage ? (
                <>
                    {light !== '' ? (
                        <img
                            src={light}
                            alt={name}
                            width={settings.logo_light_size?.width}
                            height={settings.logo_light_size?.height}
                            className={`s-logo__img ${dark !== '' ? 's-logo__img--paired' : ''}`}
                        />
                    ) : null}
                    {dark !== '' ? (
                        <img
                            src={dark}
                            alt={name}
                            width={settings.logo_dark_size?.width}
                            height={settings.logo_dark_size?.height}
                            className={`s-logo__img s-logo__img--dark ${light === '' ? 's-logo__img--only' : ''}`}
                        />
                    ) : null}
                </>
            ) : (
                <>
                    <span className="s-logo__mark" aria-hidden="true">
                        {BAR_HEIGHTS.map((height, index) => (
                            <i key={index} style={{ height: `${height}px` }} />
                        ))}
                    </span>
                    <span className="s-logo__name">
                        <LogoName name={name} />
                    </span>
                </>
            )}
        </Link>
    );
}
