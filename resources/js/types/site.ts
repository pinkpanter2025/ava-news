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
