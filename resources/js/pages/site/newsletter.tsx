import { Head } from '@inertiajs/react';
import { NewsletterBox } from '@/components/site/newsletter-box';
import { useTranslation } from '@/hooks/use-translation';

/** صفحه‌ی عضویت خبرنامه (همان جعبه‌ی صفحه اصلی) */
export default function Newsletter() {
    const { t } = useTranslation();

    return (
        <div className="s-wrap s-staticpage">
            <Head title={t('home.newsletter_button')} />
            <NewsletterBox />
        </div>
    );
}
