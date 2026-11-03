import { Form, Head } from '@inertiajs/react';
import { AuthCard, Field, PasswordField } from '@/components/site/auth-ui';
import { store } from '@/routes/password/confirm';

/** تأیید دوباره‌ی رمز پیش از کار حساس */
export default function ConfirmPassword() {
    return (
        <AuthCard
            title="تأیید رمز"
            description="این بخش حساس است؛ لطفاً رمز خود را دوباره وارد کنید."
        >
            <Head title="تأیید رمز" />
            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="s-form s-form--plain"
            >
                {({ processing, errors }) => (
                    <>
                        <Field
                            id="password"
                            label="رمز عبور"
                            error={errors.password}
                        >
                            <PasswordField
                                id="password"
                                name="password"
                                autoComplete="current-password"
                                autoFocus
                                error={errors.password}
                            />
                        </Field>
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                            data-test="confirm-password-button"
                        >
                            تأیید
                        </button>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
