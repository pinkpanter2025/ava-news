import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';
import type { ListingPageProps } from '@/types';

/** انتخاب روز برای آرشیو (سال، ماه، روز)؛ شمسی در نسخه‌ی فارسی و میلادی در انگلیسی */
export function ArchivePicker({
    archive,
}: {
    archive: NonNullable<ListingPageProps['archive']>;
}) {
    const { t, locale } = useTranslation();
    const [year, setYear] = useState(archive.year);
    const [month, setMonth] = useState(archive.month);
    const [day, setDay] = useState(archive.day);
    const number = (value: number) =>
        locale === 'fa'
            ? value.toLocaleString('fa-IR', { useGrouping: false })
            : String(value);
    const years = Array.from(
        { length: 6 },
        (_, index) => archive.current_year - index,
    );
    // اسفند فقط در سال کبیسه ۳۰ روز دارد؛ میلادی طول واقعی ماه را می‌گیرد.
    const daysInMonth =
        archive.calendar === 'gregorian'
            ? new Date(year, month, 0).getDate()
            : month === 12
              ? archive.leap_year
                  ? 30
                  : 29
              : month <= 6
                ? 31
                : 30;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const pad = (value: number) => String(value).padStart(2, '0');
        router.get(`${localePrefix(locale)}/archive`, {
            date: `${year}-${pad(month)}-${pad(Math.min(day, daysInMonth))}`,
        });
    };

    return (
        <form className="s-archive" onSubmit={submit}>
            <div className="s-form__cell">
                <label htmlFor="ar-year" className="s-label">
                    {t('archive.year')}
                </label>
                <select
                    id="ar-year"
                    className="s-field"
                    value={year}
                    onChange={(event) => setYear(Number(event.target.value))}
                >
                    {years.map((value) => (
                        <option key={value} value={value}>
                            {number(value)}
                        </option>
                    ))}
                </select>
            </div>
            <div className="s-form__cell">
                <label htmlFor="ar-month" className="s-label">
                    {t('archive.month')}
                </label>
                <select
                    id="ar-month"
                    className="s-field"
                    value={month}
                    onChange={(event) => setMonth(Number(event.target.value))}
                >
                    {archive.months.map((name, index) => (
                        <option key={name} value={index + 1}>
                            {name}
                        </option>
                    ))}
                </select>
            </div>
            <div className="s-form__cell">
                <label htmlFor="ar-day" className="s-label">
                    {t('archive.day')}
                </label>
                <select
                    id="ar-day"
                    className="s-field"
                    value={Math.min(day, daysInMonth)}
                    onChange={(event) => setDay(Number(event.target.value))}
                >
                    {Array.from(
                        { length: daysInMonth },
                        (_, index) => index + 1,
                    ).map((value) => (
                        <option key={value} value={value}>
                            {number(value)}
                        </option>
                    ))}
                </select>
            </div>
            <button type="submit" className="s-btn s-btn--primary">
                {t('archive.show')}
            </button>
        </form>
    );
}
