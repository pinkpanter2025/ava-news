import { Link, usePage } from '@inertiajs/react';
import { SiteLogo } from '@/components/site/site-logo';
import { SocialIcon } from '@/components/site/social-icon';
import { useTranslation } from '@/hooks/use-translation';
import { pickText } from '@/lib/site';
import type { MenuNode } from '@/types';

/** ستون لینک‌های فوتر؛ عنوان ستون همان عنوان منو در سازنده‌ی منو است */
function LinkColumn({ title, items }: { title: string; items: MenuNode[] }) {
    if (items.length === 0) {
        return null;
    }

    return (
        <nav className="s-footer__col" aria-label={title}>
            <h2 className="s-footer__title">{title}</h2>
            <ul className="s-footer__links">
                {items.map((item) => (
                    <li key={item.id}>
                        <Link href={item.url}>
                            <span
                                className="s-footer__arrow"
                                aria-hidden="true"
                            >
                                <svg
                                    viewBox="0 0 24 24"
                                    width="14"
                                    height="14"
                                    fill="none"
                                    stroke="currentColor"
                                    strokeWidth="2"
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                >
                                    <path d="M19 12H5M11 6l-6 6 6 6" />
                                </svg>
                            </span>
                            {item.title}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

/**
 * فوتر چهارستونه: معرفی و شبکه‌های اجتماعی | دسته‌بندی‌ها | لینک‌های سریع | تماس با ما، و نوار حقوق.
 * محتوای ستون‌ها از سازنده‌ی منو (دو منوی فوتر) و تنظیمات سایت (معرفی، تماس، شبکه‌ها، متن فوتر) می‌آید.
 */
export function SiteFooter() {
    const { t, locale } = useTranslation();
    const { site, features, settings } = usePage().props;
    const siteName =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');
    const intro = pickText(settings.short_intro, locale);
    const footerText =
        pickText(settings.footer_text, locale) ||
        t('footer.rights', { name: siteName });
    const socialLinks = features.social_links
        ? (settings.social_links ?? [])
        : [];
    const address = pickText(settings.contact_address, locale);
    const hasContact = Boolean(
        settings.contact_email || settings.contact_phone || address !== '',
    );

    return (
        <footer className="s-footer" aria-label={t('footer.aria')}>
            <div className="s-wrap s-footer__top">
                <div className="s-footer__brand">
                    <SiteLogo onDark />
                    {intro !== '' ? (
                        <p className="s-footer__text">{intro}</p>
                    ) : null}
                    {socialLinks.length > 0 ? (
                        <div
                            className="s-footer__social"
                            role="group"
                            aria-label={t('footer.social')}
                        >
                            {/* هر شبکه‌ی تعریف‌شده همیشه دیده می‌شود؛ بدون لینک فقط آیکون کم‌رنگ است (نه لینک خالی) */}
                            {socialLinks.map((link, index) =>
                                link.url ? (
                                    <a
                                        key={`${index}-${link.name}`}
                                        href={link.url}
                                        aria-label={link.name}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="s-footer__social-item"
                                    >
                                        <SocialIcon link={link} />
                                    </a>
                                ) : (
                                    <span
                                        key={`${index}-${link.name}`}
                                        role="img"
                                        aria-label={link.name}
                                        className="s-footer__social-item s-footer__social-item--off"
                                    >
                                        <SocialIcon link={link} />
                                    </span>
                                ),
                            )}
                        </div>
                    ) : null}
                </div>

                <LinkColumn
                    title={site.footer_titles.footer_categories}
                    items={site.menus.footer_categories}
                />
                <LinkColumn
                    title={site.footer_titles.footer}
                    items={site.menus.footer}
                />

                {hasContact ? (
                    <div className="s-footer__col">
                        <h2 className="s-footer__title">
                            {t('footer.contact')}
                        </h2>
                        <ul className="s-footer__contact">
                            {settings.contact_email ? (
                                <li dir="ltr">
                                    <a
                                        href={`mailto:${settings.contact_email}`}
                                    >
                                        {settings.contact_email}
                                    </a>
                                </li>
                            ) : null}
                            {settings.contact_phone ? (
                                <li dir="ltr">
                                    <a
                                        href={`tel:${settings.contact_phone.replace(/[^\d+]/g, '')}`}
                                    >
                                        {settings.contact_phone}
                                    </a>
                                </li>
                            ) : null}
                            {address !== '' ? <li>{address}</li> : null}
                        </ul>
                    </div>
                ) : null}
            </div>
            <div className="s-wrap s-footer__bottom">{footerText}</div>
        </footer>
    );
}
