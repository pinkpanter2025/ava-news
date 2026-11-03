import { Head, Link, usePage } from '@inertiajs/react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';

/** صفحه‌ی ۴۰۴ اختصاصی با جستجو و پیوند به صفحه اصلی و دسته‌ها */
export default function NotFound() {
    const { t, locale } = useTranslation();
    const { site } = usePage().props;
    const prefix = localePrefix(locale);

    return (
        <div className="s-wrap s-staticpage">
            <Head title={t('notfound.title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="s-notice">
                <div className="s-notice__code" aria-hidden="true">
                    {locale === 'fa' ? '۴۰۴' : '404'}
                </div>
                <h1 className="s-listing__title">{t('notfound.title')}</h1>
                <p>{t('notfound.text')}</p>

                {/* فرم ساده: بدون وابستگی به جاوااسکریپت هم کار می‌کند */}
                <form
                    role="search"
                    action={`${prefix}/search`}
                    method="get"
                    className="s-search s-search--static"
                >
                    <label htmlFor="nf-search" className="s-sr">
                        {t('header.search_label')}
                    </label>
                    <input
                        id="nf-search"
                        name="q"
                        type="search"
                        className="s-search__input"
                        placeholder={t('header.search_placeholder')}
                        maxLength={100}
                    />
                    <button type="submit" className="s-search__btn">
                        {t('header.search_button')}
                    </button>
                </form>

                <div className="s-chips">
                    <Link
                        href={prefix || '/'}
                        className="s-btn s-btn--primary s-btn--link"
                    >
                        {t('notfound.home')}
                    </Link>
                    {site.menus.header.slice(0, 6).map((item) => (
                        <Link
                            key={item.id}
                            href={item.url}
                            className="s-tagchip"
                        >
                            {item.title}
                        </Link>
                    ))}
                </div>
            </div>
        </div>
    );
}
