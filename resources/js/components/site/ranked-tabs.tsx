import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import type { NewsCard } from '@/types';

type Tab = { id: 'most' | 'hot'; label: string; items: NewsCard[] };

/** فهرست شماره‌دار کنار اسلایدر: «پربازدیدترین» و «داغ‌ترین» (هر کدام فقط اگر ویژگی‌اش روشن و خبر دارد) */
export function RankedTabs({
    mostViewed,
    hottest,
}: {
    mostViewed: NewsCard[];
    hottest: NewsCard[];
}) {
    const { t, locale } = useTranslation();
    const tabs: Tab[] = [
        { id: 'most', label: t('home.most_viewed'), items: mostViewed },
        { id: 'hot', label: t('home.hottest'), items: hottest },
    ];
    const available = tabs.filter((tab) => tab.items.length > 0);
    const [active, setActive] = useState<Tab['id']>(available[0]?.id ?? 'most');

    if (available.length === 0) {
        return null;
    }

    const current = available.find((tab) => tab.id === active) ?? available[0];
    const number = (value: number) =>
        locale === 'fa' ? value.toLocaleString('fa-IR') : String(value);

    return (
        <aside className="s-ranked">
            <div className="s-tabs" role="tablist">
                {available.map((tab) => (
                    <button
                        key={tab.id}
                        type="button"
                        role="tab"
                        id={`tab-${tab.id}`}
                        aria-selected={tab.id === current.id}
                        aria-controls="ranked-panel"
                        className={`s-tab ${tab.id === current.id ? 's-tab--on' : ''}`}
                        onClick={() => setActive(tab.id)}
                    >
                        {tab.label}
                    </button>
                ))}
            </div>
            <div
                id="ranked-panel"
                className="s-ranked__panel"
                role="tabpanel"
                aria-labelledby={`tab-${current.id}`}
            >
                {current.items.map((news, position) => (
                    <Link
                        href={news.url}
                        className="s-ranked__item"
                        key={news.id}
                    >
                        <span className="s-ranked__num" aria-hidden="true">
                            {number(position + 1)}
                        </span>
                        <span className="s-ranked__text">
                            <span className="s-ranked__title">
                                {news.title}
                            </span>
                            <span className="s-meta">
                                {news.date} · {news.views}
                            </span>
                        </span>
                    </Link>
                ))}
            </div>
        </aside>
    );
}
