import { Head, Link, usePage } from '@inertiajs/react';
import { AdBanner } from '@/components/site/ad-banner';
import { HeroSlider } from '@/components/site/hero-slider';
import { NewsletterBox } from '@/components/site/newsletter-box';
import {
    NewsCard,
    NewsImage,
    NewsRow,
    TypeIcon,
} from '@/components/site/news-card';
import { RankedTabs } from '@/components/site/ranked-tabs';
import { SectionHeading } from '@/components/site/section-heading';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix, pickText } from '@/lib/site';
import type { HomePageProps } from '@/types';

/** صفحه اصلی: هر بخش فقط وقتی داده دارد (و ویژگی‌اش روشن است) نمایش داده می‌شود */
export default function Home({
    slider,
    most_viewed,
    hottest,
    latest,
    selected,
    category_blocks,
    multimedia,
    ads,
}: HomePageProps) {
    const { t, locale } = useTranslation();
    const { settings, features } = usePage().props;
    const prefix = localePrefix(locale);
    const siteName =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');
    const tagline = pickText(settings.site_tagline, locale);
    const hasTop =
        slider.length > 0 || most_viewed.length > 0 || hottest.length > 0;

    return (
        <div className="s-wrap s-home">
            <Head title={tagline ? `${siteName} | ${tagline}` : siteName} />
            {/* عنوان اصلی صفحه برای صفحه‌خوان‌ها؛ طراحی صفحه اصلی عنوان دیداری ندارد */}
            <h1 className="s-sr">
                {tagline ? `${siteName} | ${tagline}` : siteName}
            </h1>

            {hasTop ? (
                <section className="s-top">
                    <div className="s-top__slider">
                        <HeroSlider slides={slider} />
                    </div>
                    <div className="s-top__side">
                        <RankedTabs
                            mostViewed={most_viewed}
                            hottest={hottest}
                        />
                    </div>
                </section>
            ) : null}

            <AdBanner ad={ads.home_top} className="s-ad--desktop" />
            <AdBanner ad={ads.mobile_home} className="s-ad--mobile" />

            {latest.length > 0 ? (
                <section className="s-split">
                    <div className="s-split__main">
                        <SectionHeading
                            title={t('home.latest')}
                            href={`${prefix}/search`}
                            more={t('home.all_news')}
                        />
                        <div className="s-grid">
                            {latest.map((news) => (
                                <NewsCard news={news} key={news.id} />
                            ))}
                        </div>
                    </div>
                    <aside className="s-split__side">
                        {selected.length > 0 ? (
                            <div>
                                <SectionHeading title={t('home.selected')} />
                                {selected.map((news) => (
                                    <NewsRow news={news} key={news.id} />
                                ))}
                            </div>
                        ) : null}
                        <AdBanner ad={ads.home_sidebar} />
                    </aside>
                </section>
            ) : null}

            {category_blocks.length > 0 ? (
                <section className="s-cats">
                    {category_blocks.map((block) => (
                        <div key={block.url}>
                            <SectionHeading
                                title={block.name}
                                href={block.url}
                                more={t('home.more')}
                            />
                            <Link href={block.top.url} className="s-cats__top">
                                <NewsImage news={block.top} />
                                <span className="s-cats__top-title">
                                    {block.top.title}
                                </span>
                            </Link>
                            {block.items.map((news) => (
                                <Link
                                    href={news.url}
                                    className="s-cats__item"
                                    key={news.id}
                                >
                                    {news.title}
                                </Link>
                            ))}
                        </div>
                    ))}
                </section>
            ) : null}

            {multimedia.length > 0 ? (
                <section className="s-media">
                    <SectionHeading
                        title={t('home.multimedia')}
                        href={`${prefix}/multimedia`}
                        more={t('home.all')}
                        onDark
                    />
                    <div className="s-media__grid">
                        {multimedia.map((news) => (
                            <Link
                                href={news.url}
                                className="s-media__item"
                                key={news.id}
                            >
                                <div className="s-media__thumb">
                                    <NewsImage news={news} />
                                    <span className="s-media__icon">
                                        <TypeIcon type={news.type} />
                                    </span>
                                </div>
                                <span className="s-media__type">
                                    {t(
                                        `type.${news.type === 'text' ? 'video' : news.type}`,
                                    )}
                                </span>
                                <span className="s-media__title">
                                    {news.title}
                                </span>
                            </Link>
                        ))}
                    </div>
                </section>
            ) : null}

            {features.newsletter ? <NewsletterBox /> : null}
        </div>
    );
}
