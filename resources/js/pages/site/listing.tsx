import { Head, Link } from '@inertiajs/react';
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

    // نتیجه‌ی جستجو یا آرشیو برای موتور جستجو بی‌ارزش است و ایندکس نمی‌شود
    const noindex =
        kind === 'search' || (kind === 'archive' && items.length === 0);
    const showSide = ad !== null || price_table.length > 0;
    // «خبر برتر»: اولین خبر صفحه‌ی اول دسته بزرگ‌تر نشان داده می‌شود
    const featured =
        kind === 'category' && pagination.current === 1 ? items[0] : undefined;

    return (
        <div className="s-wrap s-listing">
            <Head title={title}>
                {noindex ? (
                    <meta name="robots" content="noindex,follow" />
                ) : null}
            </Head>

            {parent ? (
                <nav className="s-crumbs">
                    <Link href={parent.url}>{parent.name}</Link>{' '}
                    <span aria-hidden="true">‹</span>
                </nav>
            ) : null}

            <header className="s-listing__head">
                <h1 className="s-listing__title">
                    {kind === 'search' && !query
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
                            {kind === 'search' && !query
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
                                        eager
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
