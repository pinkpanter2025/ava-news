import { ContactSection } from '@/components/site/contact-section';

/**
 * صفحه‌ی ثابت (درباره ما، قوانین و ...)؛ متن را سرور در ذخیره با لیست سفید پاک‌سازی کرده است.
 * اگر «نمایش فرم تماس» برای صفحه روشن باشد، فرم و اطلاعات تماس همیشه زیر متن می‌آید.
 */
export default function StaticPage({
    title,
    body,
    show_contact_form = false,
    captcha = false,
}: {
    title: string;
    body: string;
    show_contact_form?: boolean;
    captcha?: boolean;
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
            {show_contact_form ? <ContactSection captcha={captcha} /> : null}
        </div>
    );
}
