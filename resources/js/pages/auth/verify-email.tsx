import { Form, Head, Link } from '@inertiajs/react';
import { AuthCard, StatusMessage } from '@/components/site/auth-ui';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

/** درخواست تأیید ایمیل بعد از ثبت‌نام */
export default function VerifyEmail({ status }: { status?: string }) {
    return (
        <AuthCard
            title="تأیید ایمیل"
            description="لینک تأیید به ایمیل شما ارسال شد. روی آن بزنید تا حساب فعال شود."
        >
            <Head title="تأیید ایمیل" />
            {status === 'verification-link-sent' ? (
                <StatusMessage>
                    لینک تأیید تازه به ایمیل شما ارسال شد.
                </StatusMessage>
            ) : null}
            <Form {...send.form()} className="s-form s-form--plain">
                {({ processing }) => (
                    <>
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                        >
                            ارسال دوباره‌ی لینک تأیید
                        </button>
                        <div className="s-auth__links">
                            <Link href={logout()} method="post" as="button">
                                خروج
                            </Link>
                        </div>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
