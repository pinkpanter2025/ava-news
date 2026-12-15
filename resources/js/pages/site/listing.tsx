import { Head, Link, usePage } from '@inertiajs/react';
import { AdBanner } from '@/components/site/ad-banner';
import { ArchivePicker } from '@/components/site/archive-picker';
import { NewsCard, NewsImage } from '@/components/site/news-card';
import { PaginationNav } from '@/components/site/pagination-nav';
import { PriceTable } from '@/components/site/price-table';
import { useTranslation } from '@/hooks/use-translation';
import type { ListingPageProps } from '@/types';

/** صفحه‌ی فهرست خبر: دسته، برچسب، نویسنده، جستجو و آرشیو */
export default function Listing({
    kind,
    heading,
    items,
    pagination,
    parent,
    subcategories,
    price_table,
    ad,
    query,
    archive,
    filters = [],
}: ListingPageProps) {
    const { t, locale } = useTranslation();
    const { seo } = usePage().props;
    const number = (value: number) =>
        locale === 'fa' ? value.toLocaleString('fa-IR') : String(value);

    const title =
        kind === 'search'
            ? t('listing.search_title', { q: heading })
            : kind === 'tag'
              ? t('listing.tag', { name: heading })
              : kind === 'author'
                ? t('listing.author', { name: heading })
                : kind === 'archive'
                  ? `${t('listing.archive')} ${heading}`
                  : heading;

    const showSide =
        kind === 'category' || ad !== null || price_table.length > 0;
    // «خبر برتر»: اولین خبر صفحه‌ی اول دسته بزرگ‌تر نشان داده می‌شود
    const featured =
        kind === 'category' && pagination.current === 1 ? items[0] : undefined;

    return (
        <div className="s-wrap s-listing">
            {/* دسته، برچسب و نویسنده عنوان را از سرور (SeoHead) می‌گیرند؛ بقیه عنوان خودشان را دارند */}
            {seo?.title ? null : <Head title={title} />}

            {parent ? (
                <nav className="s-crumbs">
                    <Link href={parent.url}>{parent.name}</Link>{' '}
                    <span aria-hidden="true">‹</span>
                </nav>
            ) : null}

            <header className="s-listing__head">
                <h1 className="s-listing__title">
                    {kind === 'search' && (!query || query.trim().length < 2)
                        ? t('header.search_button')
                        : title}
                </h1>
                {pagination.total > 0 ? (
                    <span className="s-meta">
                        {t('listing.count', { n: number(pagination.total) })}
                    </span>
                ) : null}
            </header>

            {archive ? <ArchivePicker archive={archive} /> : null}

            {filters.length > 0 ? (
                <nav aria-label={heading} className="s-chips">
                    {filters.map((filter) => (
                        <Link
                            key={filter.url}
                            href={filter.url}
                            className={`s-tagchip ${filter.active ? 's-tagchip--on' : ''}`}
                            aria-current={filter.active ? 'page' : undefined}
                        >
                            {filter.label}
                        </Link>
                    ))}
                </nav>
            ) : null}

            {subcategories.length > 0 ? (
                <nav
                    aria-label={t('listing.subcategories')}
                    className="s-chips"
                >
                    {subcategories.map((sub) => (
                        <Link
                            key={sub.url}
                            href={sub.url}
                            className="s-tagchip"
                        >
                            {sub.name}
                        </Link>
                    ))}
                </nav>
            ) : null}

            <div className="s-listing__layout">
                <div className="s-listing__main">
                    {items.length === 0 ? (
                        <p className="s-empty">
                            {kind === 'search' &&
                            (!query || query.trim().length < 2)
                                ? t('listing.search_empty_term')
                                : t('listing.empty')}
                        </p>
                    ) : (
                        <>
                            {featured ? (
                                <Link
                                    href={featured.url}
                                    className="s-featured"
                                >
                                    <NewsImage
                                        news={featured}
                                        size="large"
                                        priority
                                    />
                                    <span className="s-featured__title">
                                        {featured.title}
                                    </span>
                                    {featured.lead ? (
                                        <span className="s-featured__lead">
                                            {featured.lead}
                                        </span>
                                    ) : null}
                                    <span className="s-meta">
                                        {featured.date} · {featured.views}{' '}
                                        {t('news.views')}
                                    </span>
                                </Link>
                            ) : null}
                            <div className="s-grid">
                                {(featured ? items.slice(1) : items).map(
                                    (news) => (
                                        <NewsCard news={news} key={news.id} />
                                    ),
                                )}
                            </div>
                            <PaginationNav pagination={pagination} />
                        </>
                    )}
                </div>

                {showSide ? (
                    <aside className="s-listing__side">
                        <PriceTable rows={price_table} />
                        <AdBanner ad={ad ?? undefined} />
                    </aside>
                ) : null}
            </div>
        </div>
    );
}
