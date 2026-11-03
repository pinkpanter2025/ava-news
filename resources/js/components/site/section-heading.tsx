import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

/** عنوان بخش با خط نارنجی زیرش و لینک «بیشتر» (فلش در راست‌چین به چپ اشاره می‌کند) */
export function SectionHeading({
    title,
    href,
    more,
    onDark = false,
}: {
    title: ReactNode;
    href?: string;
    more?: string;
    onDark?: boolean;
}) {
    return (
        <div className={`s-secrow ${onDark ? 's-secrow--dark' : ''}`}>
            <h2 className="s-sec">{title}</h2>
            {href && more ? (
                <Link href={href} className="s-more">
                    {more} <span aria-hidden="true">←</span>
                </Link>
            ) : null}
        </div>
    );
}
