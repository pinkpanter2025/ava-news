import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    AuthCard,
    Field,
    StatusMessage,
    TextInput,
} from '@/components/site/auth-ui';
import { CaptchaField } from '@/components/site/captcha-field';
import { login } from '@/routes';
import { email } from '@/routes/password';

/** درخواست لینک بازیابی رمز (فقط وقتی سرویس ایمیل روشن است) */
export default function ForgotPassword({ status }: { status?: string }) {
    const { captchaEnabled } = usePage().props;
    const [captchaVersion, setCaptchaVersion] = useState(0);

    return (
        <AuthCard
            title="فراموشی رمز"
            description="ایمیل خود را وارد کنید تا لینک بازیابی رمز برایتان ارسال شود."
        >
            <Head title="فراموشی رمز" />
            {status ? <StatusMessage>{status}</StatusMessage> : null}
            <Form
                {...email.form()}
                className="s-form s-form--plain"
                onFinish={() => setCaptchaVersion((current) => current + 1)}
            >
                {({ processing, errors }) => (
                    <>
                        <Field id="email" label="ایمیل" error={errors.email}>
                            <TextInput
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="email"
                                autoFocus
                                dir="ltr"
                                error={errors.email}
                            />
                        </Field>
                        {captchaEnabled ? (
                            <CaptchaField
                                id="captcha"
                                scope="forgot"
                                name="captcha"
                                version={captchaVersion}
                                error={errors.captcha}
                            />
                        ) : null}
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                            data-test="email-password-reset-link-button"
                        >
                            ارسال لینک بازیابی
                        </button>
                        <div className="s-auth__links">
                            <Link href={login()}>بازگشت به ورود</Link>
                        </div>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
