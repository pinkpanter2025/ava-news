import { Form, Head, Link, usePage } from '@inertiajs/react';
import {
    AuthCard,
    Field,
    PasswordField,
    StatusMessage,
    TextInput,
} from '@/components/site/auth-ui';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

type Props = {
    status?: string;
    canResetPassword: boolean;
};

/** ورود عضو سایت (ایمیل و رمز) */
export default function Login({ status, canResetPassword }: Props) {
    const { features } = usePage().props;
    return (
        <AuthCard
            title="ورود به حساب"
            description="ایمیل و رمز خود را وارد کنید."
        >
            <Head title="ورود" />
            {status ? <StatusMessage>{status}</StatusMessage> : null}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="s-form s-form--plain"
            >
                {({ processing, errors }) => (
                    <>
                        <Field id="email" label="ایمیل" error={errors.email}>
                            <TextInput
                                id="email"
                                type="email"
                                name="email"
                                required
                                autoFocus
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
                                autoComplete="current-password"
                                error={errors.password}
                            />
                        </Field>

                        <label className="s-check">
                            <input type="checkbox" name="remember" />
                            <span>مرا به خاطر بسپار</span>
                        </label>

                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                            data-test="login-button"
                        >
                            ورود
                        </button>

                        <div className="s-auth__links">
                            {canResetPassword ? (
                                <Link href={request()}>
                                    رمز را فراموش کرده‌اید؟
                                </Link>
                            ) : null}
                            {features.member_registration === false ? null : (
                                <span>
                                    حساب ندارید؟{' '}
                                    <Link href={register()}>ثبت‌نام</Link>
                                </span>
                            )}
                        </div>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
