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

    return (
        <div className="s-wrap s-home">
            <Head title={tagline ? `${siteName} | ${tagline}` : siteName} />
            {/* عنوان اصلی صفحه برای صفحه‌خوان‌ها؛ طراحی صفحه اصلی عنوان دیداری ندارد */}
            <h1 className="s-sr">
                {tagline ? `${siteName} | ${tagline}` : siteName}
            </h1>

            {/*
              چیدمان دو ستونی (دسکتاپ): ستون اصلی (اسلایدر، آخرین اخبار، دسته‌ها، چندرسانه‌ای) و ستون کناری ۳۰۰ پیکسلی
              (تب پربازدید، تبلیغ، گزیده، تبلیغ دوم). تبلیغ فقط در ستون کناری است و بین اخبار نیست.
              در موبایل هر دو ستون به یک ستون تبدیل می‌شوند و ترتیب نمایش با data-m تعیین می‌شود:
              اسلایدر، تب، گزیده، آخرین اخبار، دسته‌ها، چندرسانه‌ای، تبلیغ‌ها.
            */}
            <div className="s-layout">
                <div className="s-layout__main">
                    {slider.length > 0 ? (
                        <section className="s-top__slider" data-m="1">
                            <HeroSlider slides={slider} />
                        </section>
                    ) : null}

                    {latest.length > 0 ? (
                        <section data-m="4">
                            <SectionHeading
                                title={t('home.latest')}
                                href={`${prefix}/search`}
                                more={t('home.all_news')}
                            />
                            <div className="s-grid s-grid--three">
                                {latest.map((news) => (
                                    <NewsCard news={news} key={news.id} />
                                ))}
                            </div>
                        </section>
                    ) : null}

                    {category_blocks.length > 0 ? (
                        <section className="s-cats" data-m="5">
                            {category_blocks.map((block) => (
                                <div key={block.url} className="s-cats__block">
                                    <SectionHeading
                                        title={block.name}
                                        href={block.url}
                                        more={t('home.more')}
                                    />
                                    <div className="s-cats__body">
                                        <Link
                                            href={block.top.url}
                                            className="s-cats__top"
                                        >
                                            <NewsImage news={block.top} />
                                            <span className="s-cats__top-title">
                                                {block.top.title}
                                            </span>
                                        </Link>
                                        <div className="s-cats__list">
                                            {block.items.map((news) => (
                                                <NewsRow
                                                    news={news}
                                                    key={news.id}
                                                />
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </section>
                    ) : null}

                    {multimedia.length > 0 ? (
                        <section className="s-media" data-m="6">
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
                </div>

                <aside className="s-layout__side">
                    {most_viewed.length > 0 || hottest.length > 0 ? (
                        <div data-m="2">
                            <RankedTabs
                                mostViewed={most_viewed}
                                hottest={hottest}
                            />
                        </div>
                    ) : null}
                    {ads.home_sidebar ? (
                        <div data-m="7">
                            <AdBanner ad={ads.home_sidebar} />
                        </div>
                    ) : null}
                    {selected.length > 0 ? (
                        <div data-m="3">
                            <SectionHeading title={t('home.selected')} />
                            {selected.map((news) => (
                                <NewsRow news={news} key={news.id} />
                            ))}
                        </div>
                    ) : null}
                    {ads.home_sidebar_2 ? (
                        <div data-m="8">
                            <AdBanner ad={ads.home_sidebar_2} />
                        </div>
                    ) : null}
                    {/* جایگاه‌های میان‌محتوا (پرچم site.home_inline_ads) فقط وقتی روشن باشند، بالای ستون اصلی */}
                    {ads.home_top || ads.mobile_home ? (
                        <div data-m="9">
                            <AdBanner
                                ad={ads.home_top}
                                className="s-ad--desktop"
                            />
                            <AdBanner
                                ad={ads.mobile_home}
                                className="s-ad--mobile"
                            />
                        </div>
                    ) : null}
                </aside>
            </div>

            {features.newsletter ? <NewsletterBox /> : null}
        </div>
    );
}
