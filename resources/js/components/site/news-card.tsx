import { Link } from '@inertiajs/react';
import { BarChart3, Mic, Play } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import type { NewsCard as NewsCardData } from '@/types';

/** تصویر شاخص خبر با بارگذاری تنبل؛ بدون تصویر، جایگاه خالی همان نسبت را نگه می‌دارد */
export function NewsImage({
    news,
    ratio = '16 / 9',
    eager = false,
    size = 'src',
}: {
    news: NewsCardData;
    ratio?: string;
    eager?: boolean;
    size?: 'src' | 'thumb' | 'large';
}) {
    if (!news.image) {
        return <div className="s-img" style={{ aspectRatio: ratio }} />;
    }

    return (
        <img
            className="s-img"
            src={news.image[size]}
            alt={news.image.alt}
            width={news.image.width}
            height={news.image.height}
            loading={eager ? 'eager' : 'lazy'}
            decoding="async"
            style={{ aspectRatio: ratio }}
        />
    );
}

/** نشان نوع محتوای چندرسانه‌ای (ویدیو، پادکست، اینفوگرافی) */
export function TypeIcon({ type }: { type: NewsCardData['type'] }) {
    if (type === 'video') {
        return <Play className="s-icon" aria-hidden="true" />;
    }

    return type === 'podcast' ? (
        <Mic className="s-icon" aria-hidden="true" />
    ) : (
        <BarChart3 className="s-icon" aria-hidden="true" />
    );
}

/** کارت عمودی خبر (تصویر، دسته، تیتر، تاریخ و بازدید) */
export function NewsCard({ news }: { news: NewsCardData }) {
    const { t } = useTranslation();

    return (
        <article className="s-card">
            <Link href={news.url} className="s-card__link">
                <div className="s-card__media">
                    <NewsImage news={news} />
                    {news.breaking ? (
                        <span className="s-badge">{t('breaking.label')}</span>
                    ) : null}
                </div>
                <div className="s-card__body">
                    {news.category ? (
                        <span className="s-cat">{news.category.name}</span>
                    ) : null}
                    <h3 className="s-card__title">{news.title}</h3>
                    <span className="s-meta">
                        {news.date} · {news.views} {t('news.views')}
                    </span>
                </div>
            </Link>
        </article>
    );
}

/** ردیف فشرده‌ی خبر با تصویر کوچک (ستون کناری) */
export function NewsRow({ news }: { news: NewsCardData }) {
    return (
        <Link href={news.url} className="s-row">
            <div className="s-row__thumb">
                <NewsImage news={news} ratio="4 / 3" size="thumb" />
            </div>
            <span className="s-row__title">{news.title}</span>
        </Link>
    );
}
