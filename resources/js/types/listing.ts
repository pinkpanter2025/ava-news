import type { AdBanner, NewsCard, PriceTickerItem } from '@/types/site';

export type Pagination = {
    current: number;
    last: number;
    total: number;
    pages: { n: number; url: string }[];
    prev: string | null;
    next: string | null;
};

/** داده‌ی صفحه‌های فهرستی (app/Services/Site/ListingPageData.php) */
export type ListingPageProps = {
    kind:
        | 'category'
        | 'tag'
        | 'author'
        | 'search'
        | 'archive'
        | 'multimedia'
        | 'saved';
    /** فیلتر نوع در صفحه‌ی چندرسانه‌ای */
    filters?: { label: string; url: string; active: boolean }[];
    heading: string;
    description: string;
    items: NewsCard[];
    pagination: Pagination;
    parent: { name: string; url: string } | null;
    subcategories: { name: string; url: string }[];
    price_table: PriceTickerItem[];
    ad: AdBanner | null;
    query?: string;
    archive?: {
        calendar: 'jalali' | 'gregorian';
        year: number;
        month: number;
        day: number;
        current_year: number;
        months: string[];
        leap_year?: boolean;
    };
};
