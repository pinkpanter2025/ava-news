import { Link, usePage } from '@inertiajs/react';
import { SiteLogo } from '@/components/site/site-logo';
import { SocialIcon } from '@/components/site/social-icon';
import { useTranslation } from '@/hooks/use-translation';
import { pickText } from '@/lib/site';

/** فوتر: معرفی کوتاه، منوی فوتر، شبکه‌های اجتماعی و متن حقوق از تنظیمات */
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
    const links = site.menus.footer;
    const socialLinks = features.social_links
        ? (settings.social_links ?? [])
        : [];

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
                            {socialLinks.map((link) => (
                                <a
                                    key={link.url}
                                    href={link.url}
                                    aria-label={link.name}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <SocialIcon link={link} />
                                </a>
                            ))}
                        </div>
                    ) : null}
                </div>

                {links.length > 0 ? (
                    <nav aria-label={t('footer.menu')}>
                        <ul className="s-footer__links">
                            {links.map((item) => (
                                <li key={item.id}>
                                    <Link href={item.url}>{item.title}</Link>
                                </li>
                            ))}
                        </ul>
                    </nav>
                ) : null}
            </div>
            <div className="s-wrap s-footer__bottom">{footerText}</div>
        </footer>
    );
}
