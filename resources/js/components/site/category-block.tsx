import { Link } from '@inertiajs/react';
import { NewsImage } from '@/components/site/news-card';
import { FrameHeading } from '@/components/site/section-heading';
import { useTranslation } from '@/hooks/use-translation';
import type { CategoryBlock as CategoryBlockData, NewsCard } from '@/types';

/** کاشی تصویری با تیتر روی تصویر (خبر شاخص، خبر بزرگ، کاشی‌های کوچک) */
function Tile({
    news,
    size = 'small',
    eager = false,
}: {
    news: NewsCard;
    size?: 'big' | 'small';
    eager?: boolean;
}) {
    return (
        <Link href={news.url} className={`s-tile s-tile--${size}`}>
            <NewsImage
                news={news}
                ratio="16 / 10"
                size={size === 'big' ? 'large' : 'src'}
                eager={eager}
            />
            <span className="s-tile__title">
                {size === 'big' && news.kicker ? (
                    <span className="s-tile__kicker">{news.kicker}</span>
                ) : null}
                {news.title}
            </span>
        </Link>
    );
}

/** کارت سفید: تصویر، تیتر دوخطی و تاریخ */
export function FrameCard({ news }: { news: NewsCard }) {
    return (
        <Link href={news.url} className="s-fcard">
            <NewsImage news={news} ratio="16 / 9" />
            <span className="s-fcard__body">
                <span className="s-fcard__title">{news.title}</span>
                <span className="s-fcard__meta">{news.date}</span>
            </span>
        </Link>
    );
}

/** ردیف فشرده: تصویر کوچک، تیتر و یک خط لید */
function ListRow({ news }: { news: NewsCard }) {
    return (
        <Link href={news.url} className="s-lrow">
            <span className="s-lrow__thumb">
                <NewsImage news={news} ratio="1 / 1" size="thumb" />
            </span>
            <span className="s-lrow__text">
                <span className="s-lrow__title">{news.title}</span>
                {news.lead ? (
                    <span className="s-lrow__lead">{news.lead}</span>
                ) : null}
            </span>
        </Link>
    );
}

/** چیدمان بدنه‌ی بلوک بر اساس سبک؛ همه با عرض خود قاب (container query) تغییر می‌کنند */
function Body({ block }: { block: CategoryBlockData }) {
    const all = [block.top, ...block.items];

    switch (block.style) {
        case 'hero_cards':
            return (
                <div className="s-cb__hero">
                    <Tile news={all[0]} size="big" />
                    {all.slice(1, 3).map((news) => (
                        <FrameCard news={news} key={news.id} />
                    ))}
                </div>
            );
        case 'row_cards':
            return (
                <div className="s-cb__row">
                    {all.slice(0, 4).map((news) => (
                        <FrameCard news={news} key={news.id} />
                    ))}
                </div>
            );
        case 'mosaic':
            return (
                <div className="s-cb__mosaic">
                    <Tile news={all[0]} size="big" />
                    <div className="s-cb__mosaic-grid">
                        {all.slice(1, 5).map((news) => (
                            <Tile news={news} key={news.id} />
                        ))}
                    </div>
                </div>
            );
        case 'list_columns':
            return (
                <div className="s-cb__cols">
                    {all.slice(0, 8).map((news) => (
                        <ListRow news={news} key={news.id} />
                    ))}
                </div>
            );
        default:
            return (
                <div className="s-cb__featured">
                    <Tile news={all[0]} size="big" />
                    <div className="s-cb__featured-list">
                        {all.slice(1, 5).map((news) => (
                            <ListRow news={news} key={news.id} />
                        ))}
                    </div>
                </div>
            );
    }
}

/** بلوک یک دسته در صفحه اصلی: قاب + عنوان + «بیشتر» + بدنه به سبک انتخاب‌شده */
export function CategoryBlock({ block }: { block: CategoryBlockData }) {
    const { t } = useTranslation();

    return (
        <section
            className={`s-frame s-cb s-cb--${block.style}`}
            aria-label={block.name}
            data-m="5"
        >
            <FrameHeading
                title={block.name}
                href={block.url}
                more={t('home.more')}
            />
            <Body block={block} />
        </section>
    );
}
