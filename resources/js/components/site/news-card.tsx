import { Link } from '@inertiajs/react';
import { BarChart3, Mic, Play } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import type { NewsCard as NewsCardData } from '@/types';

/** راهنمای عرض نمایش تصویر برای انتخاب نسخه‌ی srcset: بزرگ (اسلایدر، خبر برتر) یا کارت معمولی */
const SIZES_LARGE = '(max-width: 1100px) 100vw, 900px';
const SIZES_CARD = '(max-width: 640px) 80vw, 320px';

/**
 * تصویر شاخص خبر با srcset چندنسخه‌ای و بارگذاری تنبل؛ بدون تصویر، جایگاه خالی همان نسبت را نگه می‌دارد.
 * priority فقط برای تصویر بالای صفحه (LCP) است: بدون lazy و با fetchpriority=high.
 * width و height همیشه گذاشته می‌شوند تا صفحه هنگام بارگذاری جابه‌جا نشود (CLS).
 */
export function NewsImage({
    news,
    ratio = '16 / 9',
    eager = false,
    priority = false,
    size = 'src',
    sizes,
}: {
    news: NewsCardData;
    ratio?: string;
    eager?: boolean;
    priority?: boolean;
    size?: 'src' | 'thumb' | 'large';
    sizes?: string;
}) {
    if (!news.image) {
        return <div className="s-img" style={{ aspectRatio: ratio }} />;
    }

    // نسخه‌ی ریز (۳۲۰) برای ردیف‌های کوچک است و srcset نمی‌خواهد
    const useSrcset = size !== 'thumb' && news.image.srcset !== '';
    const loadNow = eager || priority;

    return (
        <img
            className="s-img"
            src={news.image[size]}
            srcSet={useSrcset ? news.image.srcset : undefined}
            sizes={
                useSrcset
                    ? (sizes ?? (size === 'large' ? SIZES_LARGE : SIZES_CARD))
                    : undefined
            }
            alt={news.image.alt}
            width={news.image.width}
            height={news.image.height}
            loading={loadNow ? 'eager' : 'lazy'}
            fetchPriority={priority ? 'high' : undefined}
            decoding={priority ? 'sync' : 'async'}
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
