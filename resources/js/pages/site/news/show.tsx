import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Bookmark,
    Calendar,
    Clock,
    Eye,
    Link2,
    Printer,
    User,
} from 'lucide-react';
import { useState } from 'react';
import { AdBanner } from '@/components/site/ad-banner';
import { CommentsSection } from '@/components/site/comments-section';
import { NewsCard, NewsRow } from '@/components/site/news-card';
import { PollBox } from '@/components/site/poll-box';
import { SectionHeading } from '@/components/site/section-heading';
import { ShareButtons } from '@/components/site/share-buttons';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';
import { pickText } from '@/lib/site';
import type { ArticlePageProps } from '@/types';

const FONT_SIZES = [15, 16, 18, 20, 22, 24];
const DEFAULT_FONT_INDEX = 2;

/** صفحه‌ی خبر: متن، ابزارها، برچسب‌ها، مرتبط‌ها، نظرسنجی، نظرات و ستون کناری */
export default function NewsShow({
    article,
    related,
    same_topic,
    most_viewed,
    poll,
    comments,
    ads,
    captcha,
    bookmarked,
}: ArticlePageProps) {
    const { t, locale } = useTranslation();
    const { features, settings, auth } = usePage().props;
    const [fontIndex, setFontIndex] = useState(DEFAULT_FONT_INDEX);
    const [, copy] = useClipboard();
    const [copied, setCopied] = useState(false);
    const fontSize = FONT_SIZES[fontIndex];
    const siteName =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');

    const copyShortLink = async () => {
        setCopied(await copy(article.short_url));
        window.setTimeout(() => setCopied(false), 2000);
    };

    return (
        <div className="s-wrap s-article-page">
            <Head title={article.title}>
                <meta name="description" content={article.lead} />
                <link rel="canonical" href={article.canonical} />
                <meta property="og:type" content="article" />
                <meta property="og:title" content={article.title} />
                <meta property="og:description" content={article.lead} />
                <meta property="og:url" content={article.canonical} />
                <meta property="og:site_name" content={siteName} />
                {article.og_image ? (
                    <meta property="og:image" content={article.og_image} />
                ) : null}
            </Head>

            <nav aria-label={t('article.breadcrumb')} className="s-crumbs">
                <ol>
                    {article.breadcrumb.map((crumb) => (
                        <li key={crumb.url}>
                            <Link href={crumb.url}>{crumb.name}</Link>
                            <span aria-hidden="true">‹</span>
                        </li>
                    ))}
                    <li aria-current="page">{article.title}</li>
                </ol>
            </nav>

            <div className="s-article-layout">
                <article className="s-article">
                    <header className="s-article__head">
                        {article.breaking || article.category ? (
                            <div className="s-article__tags">
                                {article.breaking ? (
                                    <span className="s-badge s-badge--inline">
                                        {t('breaking.label')}
                                    </span>
                                ) : null}
                                {article.category ? (
                                    <Link
                                        href={article.category.url}
                                        className="s-article__cat"
                                    >
                                        {article.category.name}
                                    </Link>
                                ) : null}
                            </div>
                        ) : null}
                        <h1 className="s-article__title">{article.title}</h1>
                        {article.lead ? (
                            <p className="s-article__lead">{article.lead}</p>
                        ) : null}
                    </header>

                    <div className="s-article__bar">
                        <div className="s-article__meta s-meta">
                            {features.show_author && article.author ? (
                                <span className="s-metaitem">
                                    <User
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {article.author.url ? (
                                        <Link href={article.author.url}>
                                            {article.author.name}
                                        </Link>
                                    ) : (
                                        article.author.name
                                    )}
                                </span>
                            ) : null}
                            {features.show_date ? (
                                <span className="s-metaitem">
                                    <Calendar
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {article.published}
                                </span>
                            ) : null}
                            {features.last_updated && article.updated ? (
                                <span className="s-metaitem">
                                    {t('article.updated')}: {article.updated}
                                </span>
                            ) : null}
                            {features.show_views ? (
                                <span className="s-metaitem">
                                    <Eye
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {article.views} {t('news.views')}
                                </span>
                            ) : null}
                            {features.reading_time &&
                            article.reading_time !== '0' &&
                            article.reading_time !== '۰' ? (
                                <span className="s-metaitem">
                                    <Clock
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {t('article.reading', {
                                        n: article.reading_time,
                                    })}
                                </span>
                            ) : null}
                        </div>
                        <div className="s-tools-row">
                            {features.font_resize ? (
                                <>
                                    <button
                                        type="button"
                                        className="s-tool"
                                        aria-label={t('article.font_up')}
                                        disabled={
                                            fontIndex === FONT_SIZES.length - 1
                                        }
                                        onClick={() =>
                                            setFontIndex((value) => value + 1)
                                        }
                                    >
                                        +A
                                    </button>
                                    <button
                                        type="button"
                                        className="s-tool"
                                        aria-label={t('article.font_down')}
                                        disabled={fontIndex === 0}
                                        onClick={() =>
                                            setFontIndex((value) => value - 1)
                                        }
                                    >
                                        −A
                                    </button>
                                </>
                            ) : null}
                            {features.print_version ? (
                                <button
                                    type="button"
                                    className="s-tool"
                                    aria-label={t('article.print')}
                                    onClick={() => window.print()}
                                >
                                    <Printer
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                </button>
                            ) : null}
                            {/* ذخیره‌ی خبر: عضو با یک کلیک؛ مهمان به صفحه‌ی ورود می‌رود؛ با خاموش بودن ورود اعضا پنهان است */}
                            {features.member_login === false ? null : (
                                <button
                                    type="button"
                                    className={`s-tool ${bookmarked ? 's-bookmark--on' : ''}`}
                                    aria-pressed={bookmarked}
                                    onClick={() =>
                                        auth.user
                                            ? router.post(
                                                  `/news/${article.id}/bookmark`,
                                                  {},
                                                  { preserveScroll: true },
                                              )
                                            : router.visit('/login')
                                    }
                                >
                                    <Bookmark
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {bookmarked
                                        ? t('article.saved')
                                        : t('article.save')}
                                </button>
                            )}
                            {features.short_link ? (
                                <button
                                    type="button"
                                    className="s-tool"
                                    onClick={copyShortLink}
                                >
                                    <Link2
                                        className="s-icon"
                                        aria-hidden="true"
                                    />
                                    {copied
                                        ? t('article.copied')
                                        : t('article.short_link')}
                                </button>
                            ) : null}
                        </div>
                    </div>

                    {article.image ? (
                        <figure className="s-article__figure">
                            <img
                                src={article.image.src}
                                alt={article.image.alt}
                                width={article.image.width}
                                height={article.image.height}
                                decoding="async"
                            />
                        </figure>
                    ) : null}

                    {/* متن را سرور در ذخیره با لیست سفید پاک‌سازی کرده است (ContentSanitizer) */}
                    <div
                        className="s-article__body"
                        style={{
                            fontSize: `${fontSize}px`,
                            lineHeight: `${Math.round(fontSize * 1.9)}px`,
                        }}
                        dangerouslySetInnerHTML={{ __html: article.body }}
                    />

                    {article.tags.length > 0 ? (
                        <div className="s-article__taglist">
                            <span className="s-article__taglabel">
                                {t('article.tags')}:
                            </span>
                            {article.tags.map((tag) => (
                                <Link
                                    key={tag.url}
                                    href={tag.url}
                                    className="s-tagchip"
                                >
                                    {tag.name}
                                </Link>
                            ))}
                        </div>
                    ) : null}

                    {features.share_buttons ? (
                        <ShareButtons
                            url={article.canonical}
                            title={article.title}
                        />
                    ) : null}

                    {features.related_news && related.length > 0 ? (
                        <section>
                            <SectionHeading title={t('article.related')} />
                            <div className="s-grid s-grid--tight">
                                {related.map((news) => (
                                    <NewsCard news={news} key={news.id} />
                                ))}
                            </div>
                        </section>
                    ) : null}

                    {poll ? <PollBox poll={poll} /> : null}

                    {features.comments ? (
                        <CommentsSection
                            newsId={article.id}
                            comments={comments}
                            captcha={captcha}
                        />
                    ) : null}
                </article>

                <aside className="s-article-side">
                    {same_topic.length > 0 ? (
                        <section>
                            <SectionHeading title={t('article.same_topic')} />
                            {same_topic.map((news) => (
                                <NewsRow news={news} key={news.id} />
                            ))}
                        </section>
                    ) : null}
                    <AdBanner ad={ads ?? undefined} />
                    {most_viewed.length > 0 ? (
                        <section>
                            <SectionHeading title={t('home.most_viewed')} />
                            {most_viewed.map((news, index) => (
                                <Link
                                    href={news.url}
                                    className="s-ranked__item"
                                    key={news.id}
                                >
                                    <span
                                        className="s-ranked__num"
                                        aria-hidden="true"
                                    >
                                        {locale === 'fa'
                                            ? (index + 1).toLocaleString(
                                                  'fa-IR',
                                              )
                                            : index + 1}
                                    </span>
                                    <span className="s-ranked__title">
                                        {news.title}
                                    </span>
                                </Link>
                            ))}
                        </section>
                    ) : null}
                </aside>
            </div>
        </div>
    );
}
