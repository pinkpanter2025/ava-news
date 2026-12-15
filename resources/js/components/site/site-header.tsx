import { Link, router, usePage } from '@inertiajs/react';
import { Moon, Search, Sun, User } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { SiteLogo } from '@/components/site/site-logo';
import { SocialIcon } from '@/components/site/social-icon';
import { useAppearance } from '@/hooks/use-appearance';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';

/** هدر: لوگو، تاریخ شمسی، آخرین بروزرسانی، جستجو، شبکه‌های اجتماعی، حالت تاریک و دکمه‌ی زبان */
export function SiteHeader() {
    const { t, locale } = useTranslation();
    const page = usePage();
    const { site, features, settings, auth, seo } = page.props;
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const [searchOpen, setSearchOpen] = useState(false);
    const [query, setQuery] = useState('');
    const isDark = resolvedAppearance === 'dark';
    // بعد از رفتن به صفحه‌ی نتیجه‌ی جستجو، پنل جستجو بسته شود.
    useEffect(() => {
        setSearchOpen(false);
    }, [page.url]);

    // hreflang آدرس معادل همین صفحه را می‌دهد؛ در نبود آن به خانه‌ی زبان مقصد می‌رویم.
    const switchHref =
        locale === 'fa'
            ? (seo?.alternates?.en ?? '/en')
            : (seo?.alternates?.fa ?? '/');

    // هدر فقط شبکه‌هایی را نشان می‌دهد که لینک دارند (جای کم هدر برای آیکون غیرفعال نیست)
    const socialLinks = features.social_links
        ? (settings.social_links ?? []).filter((link) => link.url)
        : [];

    const submitSearch = (event: FormEvent) => {
        event.preventDefault();
        const text = query.trim();
        if (text !== '') {
            router.get(`${localePrefix(locale)}/search`, { q: text });
        }
    };

    return (
        <header className="s-wrap s-header">
            <SiteLogo />

            <div className="s-header__date">
                <strong>{site.date_label}</strong>
                {site.last_updated ? (
                    <span className="s-meta">
                        {t('header.last_updated')}: {site.last_updated}
                    </span>
                ) : null}
            </div>

            <form
                role="search"
                className={`s-search ${searchOpen ? 's-search--open' : ''}`}
                onSubmit={submitSearch}
            >
                <label htmlFor="site-search" className="s-sr">
                    {t('header.search_label')}
                </label>
                <input
                    id="site-search"
                    name="q"
                    type="search"
                    className="s-search__input"
                    placeholder={t('header.search_placeholder')}
                    value={query}
                    maxLength={100}
                    onChange={(event) => setQuery(event.target.value)}
                />
                <button type="submit" className="s-search__btn">
                    {t('header.search_button')}
                </button>
            </form>

            <div className="s-tools">
                <button
                    type="button"
                    className="s-iconbtn s-only-mobile"
                    aria-label={t('header.search_toggle')}
                    aria-expanded={searchOpen}
                    onClick={() => setSearchOpen((value) => !value)}
                >
                    <Search className="s-icon" aria-hidden="true" />
                </button>

                {socialLinks.length > 0 ? (
                    <>
                        <div className="s-tools__social">
                            {socialLinks.map((link) => (
                                <a
                                    key={link.name}
                                    href={link.url ?? undefined}
                                    className="s-iconbtn"
                                    aria-label={link.name}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <SocialIcon link={link} />
                                </a>
                            ))}
                        </div>
                        <span className="s-tools__divider" aria-hidden="true" />
                    </>
                ) : null}

                {/* مسیرهای عضویت فقط در فارسی وجود دارند؛ نسخه‌ی انگلیسی لینک ۴۰۴ نشان نمی‌دهد. */}
                {locale === 'fa' && features.member_login !== false ? (
                    auth.user ? (
                        <Link
                            href="/profile"
                            className="s-iconbtn"
                            aria-label={t('header.profile')}
                        >
                            <User className="s-icon" aria-hidden="true" />
                        </Link>
                    ) : (
                        <Link
                            href="/login"
                            className="s-iconbtn s-iconbtn--text"
                        >
                            {t('header.login')}
                        </Link>
                    )
                ) : null}

                {features.dark_mode ? (
                    <button
                        type="button"
                        className="s-iconbtn"
                        aria-pressed={isDark}
                        aria-label={
                            isDark
                                ? t('header.light_mode')
                                : t('header.dark_mode')
                        }
                        onClick={() =>
                            updateAppearance(isDark ? 'light' : 'dark')
                        }
                    >
                        {isDark ? (
                            <Sun className="s-icon" aria-hidden="true" />
                        ) : (
                            <Moon className="s-icon" aria-hidden="true" />
                        )}
                    </button>
                ) : null}

                {features.language_switch ? (
                    // لینک ساده (نه Inertia): جهت و زبان کل صفحه عوض می‌شود
                    <a
                        href={switchHref}
                        className="s-iconbtn s-iconbtn--text"
                        hrefLang={locale === 'fa' ? 'en' : 'fa'}
                        lang={locale === 'fa' ? 'en' : 'fa'}
                        aria-label={t('header.switch_language_label')}
                    >
                        {locale === 'fa' ? 'EN' : 'FA'}
                    </a>
                ) : null}
            </div>
        </header>
    );
}
