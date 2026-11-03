import { Form, Head } from '@inertiajs/react';
import {
    AuthCard,
    Field,
    PasswordField,
    TextInput,
} from '@/components/site/auth-ui';
import { update } from '@/routes/password';

type Props = {
    token: string;
    email: string;
    passwordRules: string;
};

/** تعیین رمز تازه با لینک بازیابی */
export default function ResetPassword({ token, email, passwordRules }: Props) {
    return (
        <AuthCard title="رمز تازه" description="رمز جدید خود را وارد کنید.">
            <Head title="رمز تازه" />
            <Form
                {...update.form()}
                transform={(data) => ({ ...data, token, email })}
                resetOnSuccess={['password', 'password_confirmation']}
                className="s-form s-form--plain"
            >
                {({ processing, errors }) => (
                    <>
                        <Field id="email" label="ایمیل" error={errors.email}>
                            <TextInput
                                id="email"
                                type="email"
                                name="email"
                                value={email}
                                readOnly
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
                                autoComplete="new-password"
                                autoFocus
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
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                                error={errors.password_confirmation}
                            />
                        </Field>
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                            data-test="reset-password-button"
                        >
                            ذخیره‌ی رمز
                        </button>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
