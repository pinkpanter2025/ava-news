/** صفحه‌ی ثابت (درباره ما، قوانین و ...)؛ متن را سرور در ذخیره با لیست سفید پاک‌سازی کرده است */
export default function StaticPage({
    title,
    body,
}: {
    title: string;
    body: string;
}) {
    return (
        <div className="s-wrap s-staticpage">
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
