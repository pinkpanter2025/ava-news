import type { AdBanner, NewsCard } from '@/types/site';

/** پیوند ساده (نام و آدرس) برای مسیر صفحه، دسته و برچسب */
export type NamedLink = { name: string; url: string };

export type ArticleData = {
    id: number;
    title: string;
    kicker: string;
    lead: string;
    /** HTML پاک‌سازی‌شده‌ی متن خبر (ContentSanitizer سمت سرور) */
    body: string;
    type: 'text' | 'video' | 'podcast' | 'infographic';
    breaking: boolean;
    path: string;
    short_path: string;
    canonical: string;
    short_url: string;
    og_image: string | null;
    image: {
        src: string;
        srcset: string;
        alt: string;
        width: number;
        height: number;
    } | null;
    category: NamedLink | null;
    breadcrumb: NamedLink[];
    author: { name: string; url: string | null } | null;
    published: string;
    updated: string | null;
    views: string;
    reading_time: string;
    tags: NamedLink[];
};

export type ArticleComment = {
    id: number;
    name: string;
    body: string;
    date: string;
    staff: boolean;
};

export type ArticlePoll = {
    id: number;
    question: string;
    voted: boolean;
    closed: boolean;
    total: string;
    options: { id: number; title: string; percent: number | null }[];
};

/** داده‌ی صفحه‌ی خبر (app/Services/Site/ArticlePageData.php) */
export type ArticlePageProps = {
    article: ArticleData;
    related: NewsCard[];
    same_topic: NewsCard[];
    most_viewed: NewsCard[];
    poll: ArticlePoll | null;
    comments: (ArticleComment & { replies: ArticleComment[] })[];
    ads: AdBanner | null;
    /** آیا فرم نظر برای این بازدیدکننده کپچا می‌خواهد (مهمان و کپچا روشن) */
    captcha: boolean;
    /** آیا عضو واردشده این خبر را ذخیره کرده است */
    bookmarked: boolean;
};
