import { Link } from '@inertiajs/react';
import { useTranslation } from '@/hooks/use-translation';
import type { Pagination } from '@/types';

/** صفحه‌بندی ساده: قبلی، شماره‌های اطراف صفحه‌ی فعلی، بعدی (آدرس‌ها از سرور می‌آید) */
export function PaginationNav({ pagination }: { pagination: Pagination }) {
    const { t, locale } = useTranslation();

    if (pagination.last <= 1) {
        return null;
    }

    const number = (value: number) =>
        locale === 'fa' ? value.toLocaleString('fa-IR') : String(value);

    return (
        <nav className="s-pagination" aria-label={t('pagination.aria')}>
            {pagination.prev ? (
                <Link href={pagination.prev} className="s-page" rel="prev">
                    {t('pagination.prev')}
                </Link>
            ) : null}
            {pagination.pages.map((page) => (
                <Link
                    key={page.n}
                    href={page.url}
                    className={`s-page ${page.n === pagination.current ? 's-page--on' : ''}`}
                    aria-current={
                        page.n === pagination.current ? 'page' : undefined
                    }
                    aria-label={t('pagination.page', { n: number(page.n) })}
                >
                    {number(page.n)}
                </Link>
            ))}
            {pagination.next ? (
                <Link href={pagination.next} className="s-page" rel="next">
                    {t('pagination.next')}
                </Link>
            ) : null}
        </nav>
    );
}
