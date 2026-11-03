import { useTranslation } from '@/hooks/use-translation';
import type { LangKey } from '@/lang/fa';

/** پیوند اشتراک‌گذاری هر شبکه؛ فقط آدرس و تیتر خبر در لینک می‌روند (بدون هیچ داده‌ی کاربر) */
const NETWORKS: {
    key: LangKey;
    build: (url: string, text: string) => string;
}[] = [
    {
        key: 'share.telegram',
        build: (url, text) => `https://t.me/share/url?url=${url}&text=${text}`,
    },
    {
        key: 'share.whatsapp',
        build: (url, text) => `https://wa.me/?text=${text}%20${url}`,
    },
    {
        key: 'share.x',
        build: (url, text) =>
            `https://twitter.com/intent/tweet?url=${url}&text=${text}`,
    },
    {
        key: 'share.eitaa',
        build: (url, text) =>
            `https://eitaa.com/share/url?url=${url}&text=${text}`,
    },
];

/** دکمه‌های اشتراک‌گذاری (تلگرام، واتساپ، ایکس، ایتا) */
export function ShareButtons({ url, title }: { url: string; title: string }) {
    const { t } = useTranslation();
    const encodedUrl = encodeURIComponent(url);
    const encodedTitle = encodeURIComponent(title);

    return (
        <div className="s-share">
            <span className="s-share__title">{t('article.share')}</span>
            {NETWORKS.map((network) => (
                <a
                    key={network.key}
                    className="s-tool"
                    href={network.build(encodedUrl, encodedTitle)}
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    {t(network.key)}
                </a>
            ))}
        </div>
    );
}
