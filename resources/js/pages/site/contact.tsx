import { Head } from '@inertiajs/react';
import { ContactSection } from '@/components/site/contact-section';
import { useTranslation } from '@/hooks/use-translation';

/** تماس با ما: فرم با کپچا و اطلاعات تماس سایت (از تنظیمات) */
export default function Contact({ captcha }: { captcha: boolean }) {
    const { t } = useTranslation();

    return (
        <div className="s-wrap s-staticpage">
            <Head title={t('contact.title')} />
            <h1 className="s-listing__title">{t('contact.title')}</h1>
            <ContactSection captcha={captcha} />
        </div>
    );
}
