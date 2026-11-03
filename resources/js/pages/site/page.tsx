import { Head } from '@inertiajs/react';

/** صفحه‌ی ثابت (درباره ما، قوانین و ...)؛ متن را سرور در ذخیره با لیست سفید پاک‌سازی کرده است */
export default function StaticPage({
    title,
    body,
    description,
    canonical,
}: {
    title: string;
    body: string;
    description: string;
    canonical: string;
}) {
    return (
        <div className="s-wrap s-staticpage">
            <Head title={title}>
                {description ? (
                    <meta name="description" content={description} />
                ) : null}
                <link rel="canonical" href={canonical} />
            </Head>
            <article className="s-staticpage__article">
                <h1 className="s-listing__title">{title}</h1>
                <div
                    className="s-article__body"
                    dangerouslySetInnerHTML={{ __html: body }}
                />
            </article>
        </div>
    );
}
