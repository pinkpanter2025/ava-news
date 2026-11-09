import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { CaptchaField } from '@/components/site/captcha-field';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix, pickText } from '@/lib/site';

/** جعبه‌ی عضویت خبرنامه (ثبت واقعی ایمیل در زیرقدم ۵ به آدرس /newsletter/subscribe وصل می‌شود) */
export function NewsletterBox() {
    const { t, locale } = useTranslation();
    const { settings, captchaEnabled } = usePage().props;
    const [captchaVersion, setCaptchaVersion] = useState(0);
    const name =
        pickText(settings.site_name, locale) ||
        (locale === 'en' ? 'Ava News' : 'آوا نیوز');
    const form = useForm({ email: '', website: '', captcha: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${localePrefix(locale)}/newsletter/subscribe`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            // کد امنیتی یک‌بارمصرف است
            onFinish: () => {
                form.setData('captcha', '');
                setCaptchaVersion((current) => current + 1);
            },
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
                {captchaEnabled ? (
                    <CaptchaField
                        id="newsletter-captcha"
                        scope="newsletter"
                        value={form.data.captcha}
                        onChange={(value) => form.setData('captcha', value)}
                        version={captchaVersion}
                        error={form.errors.captcha}
                    />
                ) : null}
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
