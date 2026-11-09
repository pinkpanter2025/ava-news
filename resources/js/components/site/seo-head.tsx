import { Head, usePage } from '@inertiajs/react';

/**
 * همه‌ی متای سئوی صفحه از یک جا: title، description، canonical، robots، Open Graph، Twitter، hreflang و فید.
 * مقدارها را سرور (PageMeta) با الگوهای مدیر ساخته؛ اینجا فقط چاپ می‌شود تا هیچ صفحه‌ای متای ناقص نداشته باشد.
 * title خالی یعنی خود صفحه عنوان می‌دهد (مثل جستجو)، پس اینجا دست نمی‌زنیم.
 */
export function SeoHead() {
    const { seo } = usePage().props;

    if (!seo) {
        return null;
    }

    const title = seo.title ?? undefined;
    const ogTitle = title ?? seo.site_name;
    const alternates = seo.alternates;

    return (
        <Head title={title}>
            <meta
                head-key="description"
                name="description"
                content={seo.description}
            />
            <meta head-key="robots" name="robots" content={seo.robots} />
            <link head-key="canonical" rel="canonical" href={seo.canonical} />

            <meta head-key="og:type" property="og:type" content={seo.type} />
            <meta
                head-key="og:site_name"
                property="og:site_name"
                content={seo.site_name}
            />
            <meta
                head-key="og:locale"
                property="og:locale"
                content={seo.locale}
            />
            <meta
                head-key="og:locale:alternate"
                property="og:locale:alternate"
                content={seo.locale_alternate}
            />
            <meta head-key="og:title" property="og:title" content={ogTitle} />
            <meta
                head-key="og:description"
                property="og:description"
                content={seo.description}
            />
            <meta head-key="og:url" property="og:url" content={seo.canonical} />

            <meta
                head-key="twitter:card"
                name="twitter:card"
                content={seo.image ? 'summary_large_image' : 'summary'}
            />
            <meta
                head-key="twitter:title"
                name="twitter:title"
                content={ogTitle}
            />
            <meta
                head-key="twitter:description"
                name="twitter:description"
                content={seo.description}
            />

            {seo.image ? (
                <meta
                    head-key="og:image"
                    property="og:image"
                    content={seo.image.url}
                />
            ) : null}
            {seo.image?.width && seo.image.height ? (
                <meta
                    head-key="og:image:width"
                    property="og:image:width"
                    content={String(seo.image.width)}
                />
            ) : null}
            {seo.image?.width && seo.image.height ? (
                <meta
                    head-key="og:image:height"
                    property="og:image:height"
                    content={String(seo.image.height)}
                />
            ) : null}
            {seo.image ? (
                <meta
                    head-key="og:image:alt"
                    property="og:image:alt"
                    content={seo.image.alt}
                />
            ) : null}
            {seo.image ? (
                <meta
                    head-key="twitter:image"
                    name="twitter:image"
                    content={seo.image.url}
                />
            ) : null}

            {seo.article?.published ? (
                <meta
                    head-key="article:published_time"
                    property="article:published_time"
                    content={seo.article.published}
                />
            ) : null}
            {seo.article?.modified ? (
                <meta
                    head-key="article:modified_time"
                    property="article:modified_time"
                    content={seo.article.modified}
                />
            ) : null}
            {seo.article?.section ? (
                <meta
                    head-key="article:section"
                    property="article:section"
                    content={seo.article.section}
                />
            ) : null}

            {alternates ? (
                <link
                    head-key="hreflang-fa"
                    rel="alternate"
                    hrefLang="fa"
                    href={alternates.fa}
                />
            ) : null}
            {alternates ? (
                <link
                    head-key="hreflang-en"
                    rel="alternate"
                    hrefLang="en"
                    href={alternates.en}
                />
            ) : null}
            {alternates ? (
                <link
                    head-key="hreflang-default"
                    rel="alternate"
                    hrefLang="x-default"
                    href={alternates.default}
                />
            ) : null}

            {seo.feeds.map((feed, index) => (
                <link
                    key={feed.href}
                    head-key={`feed-${index}`}
                    rel="alternate"
                    type="application/rss+xml"
                    title={feed.title}
                    href={feed.href}
                />
            ))}
        </Head>
    );
}
