import { useTranslation } from '@/hooks/use-translation';
import type { AdBanner as AdBannerData } from '@/types';

/** تبلیغ یک جایگاه (تصویری یا کدی)؛ لینک تبلیغ تصویری در تب جدید و بدون ارسال referrer باز می‌شود */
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

    // تبلیغ کدی هرگز مستقیم در صفحه تزریق نمی‌شود: iframe با sandbox و بدون مجوز هم‌مبدأ که سند جدای
    // /ad-frame/{key} (با CSP و sandbox خودش) را باز می‌کند؛ پس کد تبلیغ به کوکی، حافظه و DOM سایت دسترسی ندارد
    if (ad.type === 'code') {
        return (
            <aside className={`s-ad ${className}`} aria-label={t('ad.label')}>
                <span className="s-ad__label">{t('ad.label')}</span>
                <iframe
                    title={ad.title}
                    src={ad.src}
                    sandbox="allow-scripts allow-popups"
                    referrerPolicy="no-referrer"
                    loading="lazy"
                    width={ad.width || undefined}
                    height={ad.height || undefined}
                    className="s-ad__frame"
                />
            </aside>
        );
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
