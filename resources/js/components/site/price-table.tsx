import { SectionHeading } from '@/components/site/section-heading';
import { useTranslation } from '@/hooks/use-translation';
import type { PriceTickerItem } from '@/types';

/** جدول قیمت صفحه‌ی اقتصاد؛ تغییر همیشه با فلش (نه فقط رنگ) */
export function PriceTable({ rows }: { rows: PriceTickerItem[] }) {
    const { t } = useTranslation();

    if (rows.length === 0) {
        return null;
    }

    return (
        <section>
            <SectionHeading title={t('price.title')} />
            <div className="s-tablewrap">
                <table className="s-table">
                    <thead>
                        <tr>
                            <th scope="col">{t('price.name')}</th>
                            <th scope="col">{t('price.value')}</th>
                            <th scope="col">{t('price.change')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={row.key}>
                                <th scope="row">{row.name}</th>
                                <td>{row.price}</td>
                                <td
                                    className={
                                        row.direction
                                            ? `s-price--${row.direction}`
                                            : undefined
                                    }
                                >
                                    {row.direction && row.change
                                        ? `${row.direction === 'up' ? '▲' : '▼'} ${row.change}`
                                        : '—'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
