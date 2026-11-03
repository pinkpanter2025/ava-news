import { Form, Head, Link } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import {
    AuthCard,
    Field,
    PasswordField,
    TextInput,
} from '@/components/site/auth-ui';
import { login } from '@/routes';
import { store } from '@/routes/register';

type Props = {
    passwordRules: string;
    captchaEnabled: boolean;
};

// آدرس تصویر کپچای ثبت‌نام؛ هر درخواست کد تازه می‌سازد
const CAPTCHA_URL = '/captcha/register';

/** ثبت‌نام عضو سایت (نام، نام کاربری، ایمیل، رمز و کپچای داخلی) */
export default function Register({ passwordRules, captchaEnabled }: Props) {
    // با تغییر این عدد مرورگر تصویر و کد تازه می‌گیرد (دکمه «کد جدید» و بعد از هر تلاش)
    const [captchaVersion, setCaptchaVersion] = useState(() => Date.now());
    const refreshCaptcha = () => setCaptchaVersion(Date.now());

    return (
        <AuthCard
            title="ثبت‌نام"
            description="با ساختن حساب می‌توانید خبرها را ذخیره کنید و بدون کد امنیتی نظر بگذارید."
        >
            <Head title="ثبت‌نام" />
            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                onFinish={refreshCaptcha}
                disableWhileProcessing
                className="s-form s-form--plain"
            >
                {({ processing, errors }) => (
                    <>
                        <Field id="name" label="نام" error={errors.name}>
                            <TextInput
                                id="name"
                                name="name"
                                required
                                autoFocus
                                autoComplete="name"
                                error={errors.name}
                            />
                        </Field>
                        <Field
                            id="username"
                            label="نام کاربری"
                            error={errors.username}
                            hint="حروف انگلیسی، عدد، نقطه و زیرخط (۳ تا ۳۰ نویسه)"
                        >
                            <TextInput
                                id="username"
                                name="username"
                                required
                                autoComplete="username"
                                minLength={3}
                                maxLength={30}
                                pattern="[A-Za-z0-9._]{3,30}"
                                dir="ltr"
                                error={errors.username}
                            />
                        </Field>
                        <Field id="email" label="ایمیل" error={errors.email}>
                            <TextInput
                                id="email"
                                type="email"
                                name="email"
                                required
                                autoComplete="email"
                                dir="ltr"
                                error={errors.email}
                            />
                        </Field>
                        <Field
                            id="password"
                            label="رمز عبور"
                            error={errors.password}
                        >
                            <PasswordField
                                id="password"
                                name="password"
                                required
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                                error={errors.password}
                            />
                        </Field>
                        <Field
                            id="password_confirmation"
                            label="تکرار رمز عبور"
                            error={errors.password_confirmation}
                        >
                            <PasswordField
                                id="password_confirmation"
                                name="password_confirmation"
                                required
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                                error={errors.password_confirmation}
                            />
                        </Field>

                        {captchaEnabled ? (
                            <Field
                                id="captcha"
                                label="کد امنیتی"
                                error={errors.captcha}
                            >
                                <div className="s-captcha__row">
                                    <img
                                        src={`${CAPTCHA_URL}?v=${captchaVersion}`}
                                        alt="تصویر کد امنیتی"
                                        width={160}
                                        height={48}
                                        className="s-captcha__img"
                                    />
                                    <button
                                        type="button"
                                        className="s-iconbtn"
                                        onClick={refreshCaptcha}
                                        aria-label="کد جدید"
                                    >
                                        <RefreshCw
                                            className="s-icon"
                                            aria-hidden="true"
                                        />
                                    </button>
                                    <input
                                        id="captcha"
                                        name="captcha"
                                        className="s-field s-captcha__input"
                                        inputMode="numeric"
                                        required
                                        autoComplete="off"
                                        placeholder="عدد داخل تصویر را وارد کنید"
                                        dir="ltr"
                                        aria-invalid={
                                            errors.captcha ? true : undefined
                                        }
                                        aria-describedby={
                                            errors.captcha
                                                ? 'captcha-error'
                                                : undefined
                                        }
                                    />
                                </div>
                            </Field>
                        ) : null}

                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                            data-test="register-user-button"
                        >
                            ساخت حساب
                        </button>
                        <div className="s-auth__links">
                            <span>
                                قبلاً ثبت‌نام کرده‌اید؟{' '}
                                <Link href={login()}>ورود</Link>
                            </span>
                        </div>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
