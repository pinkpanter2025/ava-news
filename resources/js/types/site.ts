/** متن دوزبانه ذخیره‌شده در تنظیمات */
export type LocalizedText = {
    fa: string;
    en: string;
};

/** یک شبکه اجتماعی سایت */
export type SocialLink = {
    name: string;
    /** null یعنی هنوز لینکی در پنل وارد نشده؛ فوتر آیکون را کم‌رنگ و غیرقابل کلیک نشان می‌دهد */
    url: string | null;
    icon: string;
    icon_url: string | null;
};

/** ویژگی‌های سایت: کلید => روشن/خاموش */
export type Features = Record<string, boolean>;

/** تنظیمات عمومی (فهرست سفید سمت سرور: app/Support/PublicSettings.php) */
export type PublicSettings = {
    site_name?: LocalizedText;
    site_tagline?: LocalizedText;
    footer_text?: LocalizedText;
    /** شبکه‌های اجتماعی فعال، به ترتیب؛ icon کلید آیکون آماده یا custom (آن‌وقت icon_url آدرس SVG است) */
    social_links?: SocialLink[];
    slider_count?: number;
    short_intro?: LocalizedText;
    contact_email?: string;
    contact_phone?: string;
    contact_address?: LocalizedText;
    /** آدرس عمومی لوگو و favicon؛ رشته‌ی خالی یعنی تنظیم نشده */
    logo_light?: string;
    logo_dark?: string;
    /** ابعاد لوگو برای width/height تصویر؛ null یعنی نامعلوم */
    logo_light_size?: { width: number; height: number } | null;
    logo_dark_size?: { width: number; height: number } | null;
    favicon?: string;
};

/** آیتم منو؛ زیرآیتم فقط یک سطح دارد */
export type MenuNode = {
    id: number;
    title: string;
    url: string;
    children?: MenuNode[];
};

/** خبر فوری در نوار بالای سایت */
export type BreakingItem = {
    id: number;
    title: string;
    url: string;
};

/** یک قلم نوار قیمت؛ اعداد از سمت سرور با ارقام و جداکننده‌ی زبان آماده شده‌اند */
export type PriceTickerItem = {
    key: string;
    name: string;
    price: string;
    change: string | null;
    direction: 'up' | 'down' | null;
};

/** داده‌ی قالب مشترک (app/Services/Site/SiteShell.php) */
export type SiteShell = {
    locale: 'fa' | 'en';
    dir: 'rtl' | 'ltr';
    date_label: string;
    last_updated: string | null;
    breaking: BreakingItem[];
    prices: PriceTickerItem[];
    menus: {
        header: MenuNode[];
        footer: MenuNode[];
        footer_categories: MenuNode[];
    };
    /** عنوان ستون‌های فوتر (عنوان منوها) */
    footer_titles: { footer: string; footer_categories: string };
};

/** کارت خبر در فهرست‌ها (app/Services/Site/NewsCardPresenter.php) */
export type NewsCard = {
    id: number;
    title: string;
    /** روتیتر اختیاری بالای تیتر؛ رشته‌ی خالی یعنی ندارد */
    kicker: string;
    lead: string;
    url: string;
    type: 'text' | 'video' | 'podcast' | 'infographic';
    breaking: boolean;
    image: {
        src: string;
        srcset: string;
        thumb: string;
        large: string;
        alt: string;
        width: number;
        height: number;
    } | null;
    category: { name: string; url: string } | null;
    date: string;
    views: string;
    reading_time: number;
};

/** بلوک یک دسته در صفحه اصلی */
/** سبک نمایش بلوک دسته (app/Enums/CategoryHomeStyle.php) */
export type CategoryHomeStyle =
    | 'featured_list'
    | 'hero_cards'
    | 'row_cards'
    | 'mosaic'
    | 'list_columns';

export type CategoryBlock = {
    name: string;
    url: string;
    style: CategoryHomeStyle;
    top: NewsCard;
    items: NewsCard[];
};

/** تبلیغ یک جایگاه: تصویری، یا کدی که فقط داخل iframe امن (آدرس جدای /ad-frame) نمایش داده می‌شود */
export type AdBanner =
    | {
          type: 'image';
          title: string;
          image: string;
          url: string | null;
          width: number;
          height: number;
      }
    | {
          type: 'code';
          title: string;
          src: string;
          width: number;
          height: number;
      };

/** داده‌ی صفحه اصلی (app/Services/Site/HomePageData.php) */
export type HomePageProps = {
    slider: NewsCard[];
    most_viewed: NewsCard[];
    hottest: NewsCard[];
    latest: NewsCard[];
    selected: NewsCard[];
    category_blocks: CategoryBlock[];
    multimedia: NewsCard[];
    ads: Partial<Record<'home_sidebar' | 'home_sidebar_2', AdBanner>>;
};

/** متای سئوی صفحه (خروجی PageMeta::resolve) */
export type SeoMeta = {
    title: string | null;
    description: string;
    canonical: string;
    robots: string;
    type: 'website' | 'article';
    site_name: string;
    locale: string;
    locale_alternate: string;
    image: {
        url: string;
        width: number | null;
        height: number | null;
        alt: string;
    } | null;
    alternates: { fa: string; en: string; default: string } | null;
    feeds: { title: string; href: string }[];
    article: {
        published: string | null;
        modified: string | null;
        section: string | null;
        author: string | null;
        tags: string[];
    } | null;
};
