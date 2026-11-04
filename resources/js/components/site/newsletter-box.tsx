import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix, pickText } from '@/lib/site';

/** جعبه‌ی عضویت خبرنامه (ثبت واقعی ایمیل در زیرقدم ۵ به آدرس /newsletter/subscribe وصل می‌شود) */
export function NewsletterBox() {
    const { t, locale } = useTranslation();
    const { settings } = usePage().props;
    const name =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');
    const form = useForm({ email: '', website: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${localePrefix(locale)}/newsletter/subscribe`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <section className="s-newsletter">
            <div>
                <h2 className="s-newsletter__title">
                    {t('home.newsletter_title', { name })}
                </h2>
                <p className="s-newsletter__text">
                    {t('home.newsletter_text')}
                </p>
            </div>
            <form className="s-newsletter__form" onSubmit={submit} noValidate>
                {/* تله‌ی ربات: برای کاربر دیده نمی‌شود */}
                <div className="s-hp" aria-hidden="true">
                    <label htmlFor="newsletter-website">Website</label>
                    <input
                        id="newsletter-website"
                        tabIndex={-1}
                        autoComplete="off"
                        value={form.data.website}
                        onChange={(event) =>
                            form.setData('website', event.target.value)
                        }
                    />
                </div>
                <label htmlFor="newsletter-email" className="s-sr">
                    {t('home.newsletter_label')}
                </label>
                <input
                    id="newsletter-email"
                    type="email"
                    name="email"
                    autoComplete="email"
                    className="s-search__input s-newsletter__input"
                    placeholder={t('home.newsletter_email')}
                    value={form.data.email}
                    onChange={(event) =>
                        form.setData('email', event.target.value)
                    }
                    aria-invalid={form.errors.email ? true : undefined}
                    aria-describedby="newsletter-status"
                />
                <button
                    type="submit"
                    className="s-btn s-btn--primary"
                    disabled={form.processing}
                >
                    {t('home.newsletter_button')}
                </button>
                <p
                    id="newsletter-status"
                    className="s-newsletter__status"
                    role="status"
                >
                    {form.errors.email ??
                        (form.recentlySuccessful
                            ? t('home.newsletter_done')
                            : '')}
                </p>
            </form>
        </section>
    );
}
