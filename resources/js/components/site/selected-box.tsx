import { Link } from '@inertiajs/react';
import { Star } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import type { NewsCard } from '@/types';

/** کادر «گزیده» ستون کناری: عنوان با نشانه‌ی نارنجی، فهرست کارت‌های کوچک بدون تصویر، ارتفاع ثابت و اسکرول داخلی */
export function SelectedBox({ items }: { items: NewsCard[] }) {
    const { t } = useTranslation();

    if (items.length === 0) {
        return null;
    }

    return (
        <section
            className="s-ranked s-selected"
            aria-label={t('home.selected')}
        >
            <div className="s-selected__head">
                <h2 className="s-selected__title">
                    <Star className="s-icon" aria-hidden="true" />
                    {t('home.selected')}
                </h2>
                <span className="s-selected__pill" aria-hidden="true" />
            </div>
            <div className="s-sidelist s-selected__panel">
                {items.map((news) => (
                    <Link
                        href={news.url}
                        className="s-sitem s-sitem--hot"
                        key={news.id}
                    >
                        <span className="s-sitem__badge" aria-hidden="true">
                            <Star className="s-icon" />
                        </span>
                        <span className="s-sitem__text">
                            <span className="s-sitem__title">{news.title}</span>
                            <span className="s-sitem__meta">{news.date}</span>
                        </span>
                    </Link>
                ))}
            </div>
        </section>
    );
}
