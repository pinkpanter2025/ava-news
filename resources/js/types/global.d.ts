import type { Auth } from '@/types/auth';
import type { Features, PublicSettings, SiteShell } from '@/types/site';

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
            settings: PublicSettings;
            site: SiteShell;
            /** آدرس نسخه‌ی فارسی و انگلیسی همین صفحه برای hreflang؛ en خالی یعنی نسخه‌ی انگلیسی ندارد */
            alternates?: { fa: string; en: string | null };
            [key: string]: unknown;
        };
    }
}
