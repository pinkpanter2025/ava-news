import type { ReactNode } from 'react';
import { BreakingBar } from '@/components/site/breaking-bar';
import { MainNav } from '@/components/site/main-nav';
import { PriceBar } from '@/components/site/price-bar';
import { SeoHead } from '@/components/site/seo-head';
import { SiteFooter } from '@/components/site/site-footer';
import { SiteHeader } from '@/components/site/site-header';
import { useTranslation } from '@/hooks/use-translation';

/**
 * قالب مشترک همه‌ی صفحه‌های سایت عمومی: نوار فوری، نوار قیمت، هدر، منو، محتوا و فوتر.
 * جهت صفحه از زبان می‌آید؛ <html> سمت سرور dir را می‌گذارد و این ریشه برای بخش‌های داخلی هم آن را تکرار می‌کند.
 */
export default function SiteLayout({ children }: { children: ReactNode }) {
    const { t, dir } = useTranslation();

    return (
        <div className="site" dir={dir}>
            <SeoHead />
            <a href="#main-content" className="s-skip">
                {t('skip.content')}
            </a>
            <BreakingBar />
            <PriceBar />
            <SiteHeader />
            <MainNav />
            <main id="main-content" className="s-main">
                {children}
            </main>
            <SiteFooter />
        </div>
    );
}
