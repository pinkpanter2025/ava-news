import { Head, Link } from '@inertiajs/react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';

/** صفحه‌ی پیام ساده (مثلاً نتیجه‌ی تأیید عضویت) */
export default function Message({
    title,
    text,
}: {
    title: string;
    text: string;
}) {
    const { t, locale } = useTranslation();

    return (
        <div className="s-wrap s-staticpage">
            <Head title={title} />
            <div className="s-notice">
                <h1 className="s-listing__title">{title}</h1>
                <p>{text}</p>
                <Link
                    href={localePrefix(locale) || '/'}
                    className="s-btn s-btn--primary s-btn--link"
                >
                    {t('notfound.home')}
                </Link>
            </div>
        </div>
    );
}
