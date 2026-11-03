import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import {
    Field,
    PasswordField,
    StatusMessage,
    TextInput,
} from '@/components/site/auth-ui';
import { logout } from '@/routes';
import { update as updatePassword } from '@/routes/user-password';
import { update as updateProfile } from '@/routes/profile';

type Props = {
    mustVerifyEmail: boolean;
    status?: string;
    avatarUrl: string | null;
    passwordRules: string;
};

const STATUS_TEXT: Record<string, string> = {
    'profile-updated': 'اطلاعات شما ذخیره شد.',
    'avatar-updated': 'تصویر پروفایل تغییر کرد.',
    'password-updated': 'رمز عبور تغییر کرد.',
    'verification-link-sent': 'لینک تأیید به ایمیل شما ارسال شد.',
};

/** پروفایل عضو: نام و ایمیل، تصویر و رمز عبور */
export default function Profile({
    mustVerifyEmail,
    status,
    avatarUrl,
    passwordRules,
}: Props) {
    const { auth } = usePage().props;
    const fileInput = useRef<HTMLInputElement>(null);
    const user = auth.user;

    const uploadAvatar = (file: File | undefined) => {
        if (file) {
            router.post(
                '/profile/avatar',
                { avatar: file },
                { forceFormData: true, preserveScroll: true },
            );
        }
    };

    return (
        <div className="s-wrap s-profile">
            <Head title="پروفایل من" />
            <h1 className="s-listing__title">پروفایل من</h1>
            {status && STATUS_TEXT[status] ? (
                <StatusMessage>{STATUS_TEXT[status]}</StatusMessage>
            ) : null}

            <nav className="s-chips" aria-label="بخش‌های حساب">
                <Link href="/saved" className="s-tagchip">
                    ذخیره‌های من
                </Link>
                <Link
                    href={logout()}
                    method="post"
                    as="button"
                    className="s-tagchip"
                >
                    خروج
                </Link>
            </nav>

            <section
                className="s-profile__block"
                aria-labelledby="avatar-title"
            >
                <h2 className="s-sec" id="avatar-title">
                    تصویر پروفایل
                </h2>
                <div className="s-profile__avatar">
                    {avatarUrl ? (
                        <img
                            src={avatarUrl}
                            alt=""
                            width={72}
                            height={72}
                            className="s-avatar"
                        />
                    ) : (
                        <span
                            className="s-avatar s-avatar--empty"
                            aria-hidden="true"
                        >
                            {user.name.slice(0, 1)}
                        </span>
                    )}
                    <div>
                        <input
                            ref={fileInput}
                            id="avatar-file"
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="s-sr"
                            onChange={(event) =>
                                uploadAvatar(event.target.files?.[0])
                            }
                        />
                        <button
                            type="button"
                            className="s-btn s-btn--primary"
                            onClick={() => fileInput.current?.click()}
                        >
                            انتخاب تصویر
                        </button>
                        <p className="s-meta">JPG، PNG یا WebP تا ۵ مگابایت</p>
                    </div>
                </div>
            </section>

            <section className="s-profile__block" aria-labelledby="info-title">
                <h2 className="s-sec" id="info-title">
                    اطلاعات حساب
                </h2>
                <Form
                    {...updateProfile.form()}
                    className="s-form s-form--plain"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field id="name" label="نام" error={errors.name}>
                                <TextInput
                                    id="name"
                                    name="name"
                                    defaultValue={user.name}
                                    required
                                    autoComplete="name"
                                    error={errors.name}
                                />
                            </Field>
                            <Field
                                id="email"
                                label="ایمیل"
                                error={errors.email}
                                hint={
                                    mustVerifyEmail && !user.email_verified_at
                                        ? 'ایمیل شما هنوز تأیید نشده است.'
                                        : undefined
                                }
                            >
                                <TextInput
                                    id="email"
                                    type="email"
                                    name="email"
                                    defaultValue={user.email}
                                    required
                                    autoComplete="email"
                                    dir="ltr"
                                    error={errors.email}
                                />
                            </Field>
                            <button
                                type="submit"
                                className="s-btn s-btn--primary"
                                disabled={processing}
                            >
                                ذخیره
                            </button>
                        </>
                    )}
                </Form>
            </section>

            <section className="s-profile__block" aria-labelledby="pass-title">
                <h2 className="s-sec" id="pass-title">
                    تغییر رمز عبور
                </h2>
                <Form
                    {...updatePassword.form()}
                    resetOnSuccess
                    className="s-form s-form--plain"
                >
                    {({ processing, errors }) => (
                        <>
                            <Field
                                id="current_password"
                                label="رمز فعلی"
                                error={errors.current_password}
                            >
                                <PasswordField
                                    id="current_password"
                                    name="current_password"
                                    autoComplete="current-password"
                                    error={errors.current_password}
                                />
                            </Field>
                            <Field
                                id="new_password"
                                label="رمز تازه"
                                error={errors.password}
                            >
                                <PasswordField
                                    id="new_password"
                                    name="password"
                                    autoComplete="new-password"
                                    passwordrules={passwordRules}
                                    error={errors.password}
                                />
                            </Field>
                            <Field
                                id="new_password_confirmation"
                                label="تکرار رمز تازه"
                                error={errors.password_confirmation}
                            >
                                <PasswordField
                                    id="new_password_confirmation"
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
                            >
                                تغییر رمز
                            </button>
                        </>
                    )}
                </Form>
            </section>
        </div>
    );
}
