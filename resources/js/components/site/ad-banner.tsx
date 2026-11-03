import { useTranslation } from '@/hooks/use-translation';
import type { AdBanner as AdBannerData } from '@/types';

/** تبلیغ تصویری یک جایگاه؛ لینک تبلیغ در تب جدید و بدون ارسال referrer باز می‌شود */
export function AdBanner({
    ad,
    className = '',
}: {
    ad: AdBannerData | undefined;
    className?: string;
}) {
    const { t } = useTranslation();

    if (!ad) {
        return null;
    }

    const image = (
        <img
            src={ad.image}
            alt={ad.title}
            width={ad.width || undefined}
            height={ad.height || undefined}
            loading="lazy"
            decoding="async"
            className="s-ad__img"
        />
    );

    return (
        <aside className={`s-ad ${className}`} aria-label={t('ad.label')}>
            <span className="s-ad__label">{t('ad.label')}</span>
            {ad.url ? (
                <a
                    href={ad.url}
                    target="_blank"
                    rel="sponsored noopener noreferrer"
                >
                    {image}
                </a>
            ) : (
                image
            )}
        </aside>
    );
}
