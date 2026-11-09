import type { Auth } from '@/types/auth';
import type {
    Features,
    PublicSettings,
    SeoMeta,
    SiteShell,
} from '@/types/site';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            features: Features;
            /** کپچای داخلی روشن است؟ (فرم‌های عمومی فیلدش را نشان می‌دهند) */
            captchaEnabled: boolean;
            settings: PublicSettings;
            site: SiteShell;
            /** آدرس نسخه‌ی فارسی و انگلیسی همین صفحه برای hreflang؛ en خالی یعنی نسخه‌ی انگلیسی ندارد */
            alternates?: { fa: string; en: string | null };
            /** متای سئوی صفحه که سرور (PageMeta) ساخته و SeoHead چاپ می‌کند */
            seo?: SeoMeta;
            [key: string]: unknown;
        };
    }
}
