import { Link, usePage } from '@inertiajs/react';
import { ChevronDown, Menu, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from '@/hooks/use-translation';

/** مسیر فعلی بدون پارامتر کوئری، برای تشخیص آیتم فعال */
function currentPath(url: string): string {
    return url.split('?')[0].split('#')[0];
}

/**
 * منوی اصلی از «سازنده منو»: دو سطح؛ در دسکتاپ زیرمنو با شناور شدن/فوکوس باز می‌شود،
 * در موبایل با دکمه‌ی همبرگری و دکمه‌ی باز و بسته کردن هر زیرمنو.
 */
export function MainNav() {
    const { t } = useTranslation();
    const page = usePage();
    const items = page.props.site.menus.header;
    const path = currentPath(page.url);
    const [open, setOpen] = useState(false);
    const [openSub, setOpenSub] = useState<number | null>(null);

    // با جابه‌جایی صفحه منوی موبایل بسته شود تا روی مقصد باز نماند.
    useEffect(() => {
        setOpen(false);
        setOpenSub(null);
    }, [page.url]);

    if (items.length === 0) {
        return null;
    }

    return (
        <nav className="s-nav" aria-label={t('nav.aria')}>
            <div className="s-wrap">
                <button
                    type="button"
                    className="s-nav__toggle"
                    aria-expanded={open}
                    aria-controls="main-menu"
                    onClick={() => setOpen((value) => !value)}
                >
                    {open ? (
                        <X className="s-icon" aria-hidden="true" />
                    ) : (
                        <Menu className="s-icon" aria-hidden="true" />
                    )}
                    {t('nav.menu')}
                </button>
                <ul
                    id="main-menu"
                    className={`s-nav__list ${open ? 's-nav__list--open' : ''}`}
                >
                    {items.map((item) => {
                        const children = item.children ?? [];
                        const subOpen = openSub === item.id;
                        const active = path === item.url;

                        return (
                            <li className="s-nav__item" key={item.id}>
                                <div className="s-nav__row">
                                    <Link
                                        href={item.url}
                                        className={`s-nav__link ${active ? 's-nav__link--active' : ''}`}
                                        aria-current={
                                            active ? 'page' : undefined
                                        }
                                    >
                                        {item.title}
                                    </Link>
                                    {children.length > 0 ? (
                                        <button
                                            type="button"
                                            className="s-nav__sub-btn"
                                            aria-expanded={subOpen}
                                            aria-label={`${t('nav.submenu')} ${item.title}`}
                                            onClick={() =>
                                                setOpenSub(
                                                    subOpen ? null : item.id,
                                                )
                                            }
                                        >
                                            <ChevronDown
                                                className="s-icon"
                                                aria-hidden="true"
                                            />
                                        </button>
                                    ) : null}
                                </div>
                                {children.length > 0 ? (
                                    <ul
                                        className={`s-nav__sub ${subOpen ? 's-nav__sub--open' : ''}`}
                                    >
                                        {children.map((child) => (
                                            <li key={child.id}>
                                                <Link href={child.url}>
                                                    {child.title}
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            </div>
        </nav>
    );
}
