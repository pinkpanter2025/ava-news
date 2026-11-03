/** متن‌های رابط سایت عمومی (فارسی)؛ کلیدها در en.ts عیناً تکرار می‌شوند */
export const fa = {
    'skip.content': 'پرش به محتوای اصلی',
    'breaking.label': 'فوری',
    'breaking.aria': 'خبرهای فوری',
    'prices.aria': 'قیمت بازار',
    'header.home': 'آوا نیوز، صفحه اصلی',
    'header.last_updated': 'آخرین بروزرسانی',
    'header.search_label': 'جستجو در اخبار',
    'header.search_placeholder': 'جستجو در اخبار…',
    'header.search_button': 'جستجو',
    'header.search_toggle': 'باز و بسته کردن جستجو',
    'header.dark_mode': 'حالت تاریک',
    'header.light_mode': 'حالت روشن',
    'header.switch_language': 'English',
    'header.switch_language_label': 'نمایش سایت به زبان انگلیسی',
    'nav.aria': 'منوی اصلی',
    'nav.menu': 'منو',
    'nav.submenu': 'زیرمنوی',
    'footer.aria': 'پاورقی',
    'footer.menu': 'پیوندها',
    'footer.social': 'شبکه‌های اجتماعی ما',
    'footer.rights': 'کلیه حقوق برای {name} محفوظ است.',
    'home.placeholder': 'محتوای صفحه اصلی در گام بعدی ساخته می‌شود.',
} as const;

export type LangKey = keyof typeof fa;
