import { Link, usePage } from '@inertiajs/react';
import { Fragment } from 'react';
import { Ticker } from '@/components/site/ticker';
import { useTranslation } from '@/hooks/use-translation';

/** نوار خبر فوری؛ فقط وقتی خبر فوریِ منقضی‌نشده هست و ویژگی روشن است (سرور فهرست خالی می‌دهد) */
export function BreakingBar() {
    const { t } = useTranslation();
    const { site, features } = usePage().props;

    if (!features.breaking_ticker || site.breaking.length === 0) {
        return null;
    }

    const weight = site.breaking.reduce(
        (sum, item) => sum + item.title.length,
        0,
    );

    return (
        <Ticker
            className="s-ticker--breaking"
            label={t('breaking.aria')}
            tag={t('breaking.label')}
            weight={weight}
        >
            {site.breaking.map((item, index) => (
                <Fragment key={item.id}>
                    {index > 0 ? (
                        <span className="s-ticker__sep" aria-hidden="true">
                            •
                        </span>
                    ) : null}
                    <span className="s-ticker__item">
                        <Link href={item.url}>{item.title}</Link>
                    </span>
                </Fragment>
            ))}
        </Ticker>
    );
}
