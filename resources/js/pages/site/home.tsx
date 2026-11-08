import { Head, Link, usePage } from '@inertiajs/react';
import { AdBanner } from '@/components/site/ad-banner';
import { HeroSlider } from '@/components/site/hero-slider';
import { NewsletterBox } from '@/components/site/newsletter-box';
import { NewsImage, TypeIcon } from '@/components/site/news-card';
import { CategoryBlock, FrameCard } from '@/components/site/category-block';
import { RankedTabs } from '@/components/site/ranked-tabs';
import { SelectedBox } from '@/components/site/selected-box';
import {
    FrameHeading,
    SectionHeading,
} from '@/components/site/section-heading';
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

    const hasStack =
        most_viewed.length > 0 || hottest.length > 0 || selected.length > 0;
    const hasAds = Boolean(ads.home_sidebar || ads.home_sidebar_2);
    // کنار اسلایدر فقط وقتی اسلایدر هست؛ بدون اسلایدر دو کادر مثل قبل در ستون کناری می‌آیند
    const stackInBand = hasStack && slider.length > 0;

    const stack = (
        <>
            {most_viewed.length > 0 || hottest.length > 0 ? (
                <div data-m="2">
                    <RankedTabs mostViewed={most_viewed} hottest={hottest} />
                </div>
            ) : null}
            {selected.length > 0 ? (
                <div data-m="3">
                    <SelectedBox items={selected} />
                </div>
            ) : null}
        </>
    );

    return (
        <div className="s-wrap s-home">
            <Head title={tagline ? `${siteName} | ${tagline}` : siteName} />
            {/* عنوان اصلی صفحه برای صفحه‌خوان‌ها؛ طراحی صفحه اصلی عنوان دیداری ندارد */}
            <h1 className="s-sr">
                {tagline ? `${siteName} | ${tagline}` : siteName}
            </h1>

            {/*
              دسکتاپ: بالا یک نوار دوستونه (اسلایدر | پربازدید و گزیده) که ارتفاع اسلایدر خودکار برابر مجموع ارتفاع دو کادر
              و فاصله‌شان می‌شود (grid stretch)؛ زیرش ستون کناری شناور فقط تبلیغ‌ها را دارد و بخش‌های اصلی دورش جریان می‌یابند
              (float + flow-root، بدون JS). موبایل: همه پشت هم با ترتیب data-m:
              اسلایدر، تب، گزیده، آخرین اخبار، دسته‌ها، چندرسانه‌ای، تبلیغ‌ها.
            */}
            <div className="s-layout">
                {slider.length > 0 ? (
                    <div
                        className={`s-top ${stackInBand ? '' : 's-top--solo'}`}
                    >
                        <section className="s-top__slider" data-m="1">
                            <HeroSlider slides={slider} />
                        </section>
                        {stackInBand ? (
                            <div className="s-top__side">{stack}</div>
                        ) : null}
                    </div>
                ) : null}

                {hasAds || (hasStack && !stackInBand) ? (
                    <aside className="s-layout__side">
                        {!stackInBand ? stack : null}
                        {ads.home_sidebar ? (
                            <div data-m="7">
                                <AdBanner ad={ads.home_sidebar} />
                            </div>
                        ) : null}
                        {ads.home_sidebar_2 ? (
                            <div data-m="8">
                                <AdBanner ad={ads.home_sidebar_2} />
                            </div>
                        ) : null}
                    </aside>
                ) : null}

                <div className="s-layout__main">
                    {latest.length > 0 ? (
                        <section
                            className="s-frame s-latest"
                            aria-label={t('home.latest')}
                            data-m="4"
                        >
                            <FrameHeading
                                title={t('home.latest')}
                                href={`${prefix}/search`}
                                more={t('home.all_news')}
                            />
                            <div className="s-latest__row">
                                {latest.map((news) => (
                                    <FrameCard news={news} key={news.id} />
                                ))}
                            </div>
                        </section>
                    ) : null}

                    {category_blocks.map((block) => (
                        <CategoryBlock key={block.url} block={block} />
                    ))}

                    {multimedia.length > 0 ? (
                        <section className="s-block s-media" data-m="6">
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
            </div>

            {features.newsletter ? <NewsletterBox /> : null}
        </div>
    );
}
