import { Form, Head, Link } from '@inertiajs/react';
import {
    AuthCard,
    Field,
    StatusMessage,
    TextInput,
} from '@/components/site/auth-ui';
import { login } from '@/routes';
import { email } from '@/routes/password';

/** درخواست لینک بازیابی رمز (فقط وقتی سرویس ایمیل روشن است) */
export default function ForgotPassword({ status }: { status?: string }) {
    return (
        <AuthCard
            title="فراموشی رمز"
            description="ایمیل خود را وارد کنید تا لینک بازیابی رمز برایتان ارسال شود."
        >
            <Head title="فراموشی رمز" />
            {status ? <StatusMessage>{status}</StatusMessage> : null}
            <Form {...email.form()} className="s-form s-form--plain">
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
