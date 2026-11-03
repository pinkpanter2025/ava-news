import { useTranslation } from '@/hooks/use-translation';

/** صفحه اصلی؛ بخش‌های اصلی در زیرقدم ۲ اضافه می‌شود */
export default function Home() {
    const { t } = useTranslation();

    return (
        <div className="s-wrap" style={{ paddingBlock: 48 }}>
            <p>{t('home.placeholder')}</p>
        </div>
    );
}
