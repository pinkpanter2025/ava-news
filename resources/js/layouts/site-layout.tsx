import { Head, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { BreakingBar } from '@/components/site/breaking-bar';
import { MainNav } from '@/components/site/main-nav';
import { PriceBar } from '@/components/site/price-bar';
import { SiteFooter } from '@/components/site/site-footer';
import { SiteHeader } from '@/components/site/site-header';
import { useTranslation } from '@/hooks/use-translation';

/**
 * قالب مشترک همه‌ی صفحه‌های سایت عمومی: نوار فوری، نوار قیمت، هدر، منو، محتوا و فوتر.
 * جهت صفحه از زبان می‌آید؛ <html> سمت سرور dir را می‌گذارد و این ریشه برای بخش‌های داخلی هم آن را تکرار می‌کند.
 */
export default function SiteLayout({ children }: { children: ReactNode }) {
    const { t, dir } = useTranslation();
    const { alternates } = usePage().props;

    return (
        <div className="site" dir={dir}>
            {/* hreflang ساده بین دو نسخه؛ فقط صفحه‌هایی که هر دو نسخه را دارند */}
            {alternates?.en ? (
                <Head>
                    <link
                        head-key="hreflang-fa"
                        rel="alternate"
                        hrefLang="fa"
                        href={alternates.fa}
                    />
                    <link
                        head-key="hreflang-en"
                        rel="alternate"
                        hrefLang="en"
                        href={alternates.en}
                    />
                    <link
                        head-key="hreflang-default"
                        rel="alternate"
                        hrefLang="x-default"
                        href={alternates.fa}
                    />
                </Head>
            ) : null}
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
