import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { CaptchaField } from '@/components/site/captcha-field';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix, pickText } from '@/lib/site';

/** تماس با ما: فرم با کپچا و اطلاعات تماس سایت (از تنظیمات) */
export default function Contact({ captcha }: { captcha: boolean }) {
    const { t, locale } = useTranslation();
    const { settings } = usePage().props;
    const form = useForm({
        name: '',
        email: '',
        subject: '',
        body: '',
        website: '',
        captcha: '',
    });
    const address = pickText(settings.contact_address, locale);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${localePrefix(locale)}/contact`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            // کد امنیتی یک‌بارمصرف است؛ بعد از هر تلاش باید خالی شود
            onFinish: () => form.setData('captcha', ''),
        });
    };

    const field = (
        id: 'name' | 'email' | 'subject',
        label: string,
        type: string = 'text',
    ) => (
        <div className="s-form__cell">
            <label htmlFor={`ct-${id}`} className="s-label">
                {label}
            </label>
            <input
                id={`ct-${id}`}
                type={type}
                className="s-field"
                value={form.data[id]}
                maxLength={id === 'email' ? 254 : 150}
                autoComplete={id === 'subject' ? 'off' : id}
                onChange={(event) => form.setData(id, event.target.value)}
                aria-invalid={form.errors[id] ? true : undefined}
                aria-describedby={
                    form.errors[id] ? `ct-${id}-error` : undefined
                }
            />
            {form.errors[id] ? (
                <p id={`ct-${id}-error`} className="s-error" role="alert">
                    {form.errors[id]}
                </p>
            ) : null}
        </div>
    );

    return (
        <div className="s-wrap s-staticpage">
            <Head title={t('contact.title')} />
            <h1 className="s-listing__title">{t('contact.title')}</h1>

            <div className="s-contact">
                <form
                    className="s-form s-contact__form"
                    onSubmit={submit}
                    noValidate
                >
                    <div className="s-form__pair">
                        {field('name', t('contact.name'))}
                        {field('email', t('comments.email'), 'email')}
                    </div>
                    {field('subject', t('contact.subject'))}

                    <div className="s-form__cell">
                        <label htmlFor="ct-body" className="s-label">
                            {t('comments.body')}
                        </label>
                        <textarea
                            id="ct-body"
                            className="s-field s-field--area"
                            maxLength={3000}
                            value={form.data.body}
                            onChange={(event) =>
                                form.setData('body', event.target.value)
                            }
                            aria-invalid={form.errors.body ? true : undefined}
                            aria-describedby={
                                form.errors.body ? 'ct-body-error' : undefined
                            }
                        />
                        {form.errors.body ? (
                            <p
                                id="ct-body-error"
                                className="s-error"
                                role="alert"
                            >
                                {form.errors.body}
                            </p>
                        ) : null}
                    </div>

                    {/* تله‌ی ربات */}
                    <div className="s-hp" aria-hidden="true">
                        <label htmlFor="ct-website">Website</label>
                        <input
                            id="ct-website"
                            tabIndex={-1}
                            autoComplete="off"
                            value={form.data.website}
                            onChange={(event) =>
                                form.setData('website', event.target.value)
                            }
                        />
                    </div>

                    {captcha ? (
                        <CaptchaField
                            id="ct-captcha"
                            scope="contact"
                            value={form.data.captcha}
                            onChange={(value) => form.setData('captcha', value)}
                            error={form.errors.captcha}
                        />
                    ) : null}

                    <div className="s-form__actions">
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={form.processing}
                        >
                            {t('contact.submit')}
                        </button>
                    </div>
                    <p className="s-status" role="status">
                        {form.recentlySuccessful ? t('contact.sent') : ''}
                    </p>
                </form>

                <aside className="s-contact__info">
                    <h2 className="s-sec">{t('contact.info')}</h2>
                    <ul>
                        {settings.contact_email ? (
                            <li>
                                <a href={`mailto:${settings.contact_email}`}>
                                    {settings.contact_email}
                                </a>
                            </li>
                        ) : null}
                        {settings.contact_phone ? (
                            <li dir="ltr">{settings.contact_phone}</li>
                        ) : null}
                        {address ? <li>{address}</li> : null}
                    </ul>
                </aside>
            </div>
        </div>
    );
}
