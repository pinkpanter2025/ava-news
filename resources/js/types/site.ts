/** متن دوزبانه ذخیره‌شده در تنظیمات */
export type LocalizedText = {
    fa: string;
    en: string;
};

/** ویژگی‌های سایت: کلید => روشن/خاموش */
export type Features = Record<string, boolean>;

/** تنظیمات عمومی (فهرست سفید سمت سرور: app/Support/PublicSettings.php) */
export type PublicSettings = {
    site_name?: LocalizedText;
    site_tagline?: LocalizedText;
    footer_text?: LocalizedText;
    social_telegram?: string;
    social_instagram?: string;
    social_x?: string;
    social_eitaa?: string;
    slider_count?: number;
};
