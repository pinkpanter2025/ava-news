import { usePage } from '@inertiajs/react';
import { Ticker } from '@/components/site/ticker';
import { useTranslation } from '@/hooks/use-translation';

/** نوار قیمت بازار؛ تغییر همیشه با فلش می‌آید تا فقط به رنگ وابسته نباشد */
export function PriceBar() {
    const { t } = useTranslation();
    const { site, features } = usePage().props;

    if (!features.price_ticker || site.prices.length === 0) {
        return null;
    }

    const weight = site.prices.reduce(
        (sum, item) =>
            sum +
            item.name.length +
            item.price.length +
            (item.change?.length ?? 0),
        0,
    );

    return (
        <Ticker
            className="s-ticker--prices"
            label={t('prices.aria')}
            weight={weight * 2}
        >
            {site.prices.map((item) => (
                <span className="s-ticker__item" key={item.key}>
                    <span className="s-price__name">{item.name}</span>
                    <span>{item.price}</span>
                    {item.direction && item.change ? (
                        <span className={`s-price--${item.direction}`}>
                            {item.direction === 'up' ? '▲' : '▼'} {item.change}
                        </span>
                    ) : null}
                </span>
            ))}
        </Ticker>
    );
}
