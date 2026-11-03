import type { ReactNode } from 'react';

type TickerProps = {
    className: string;
    label: string;
    tag?: string;
    children: ReactNode;
    /** تعداد نویسه‌ها برای تعیین سرعت (متن بلندتر = زمان بیشتر) */
    weight: number;
};

/**
 * نوار متحرک مشترک: محتوا دو بار پشت هم می‌آید تا حلقه بدون پرش باشد.
 * نسخه‌ی دوم aria-hidden است تا صفحه‌خوان متن را دوبار نخواند؛
 * با نگه داشتن نشانگر می‌ایستد و با «کاهش حرکت» ثابت می‌شود (CSS).
 */
export function Ticker({
    className,
    label,
    tag,
    children,
    weight,
}: TickerProps) {
    // سرعت ثابت تقریبی؛ حداقل ۲۰ ثانیه تا نوار کوتاه خیلی تند نچرخد
    const duration = Math.max(20, Math.round(weight * 0.28));

    return (
        <div
            className={`s-ticker ${className}`}
            role="region"
            aria-label={label}
        >
            <div className="s-wrap s-ticker__row">
                {tag ? <span className="s-tag">{tag}</span> : null}
                <div className="s-ticker__viewport">
                    <div
                        className="s-ticker__track"
                        style={
                            {
                                '--ticker-duration': `${duration}s`,
                            } as React.CSSProperties
                        }
                    >
                        <div className="s-ticker__group">{children}</div>
                        <div className="s-ticker__group" aria-hidden="true">
                            {children}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
