/** متن دوزبانه ذخیره‌شده در تنظیمات */
export type LocalizedText = {
    fa: string;
    en: string;
};

/** یک شبکه اجتماعی سایت */
export type SocialLink = {
    name: string;
    url: string;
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
    };
};
