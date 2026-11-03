import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { AuthCard, Field, TextInput } from '@/components/site/auth-ui';
import { store } from '@/routes/two-factor/login';

/** کد ورود دومرحله‌ای (کد برنامه‌ی احراز هویت یا کد بازیابی) */
export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);

    return (
        <AuthCard
            title={recovery ? 'کد بازیابی' : 'کد ورود دومرحله‌ای'}
            description={
                recovery
                    ? 'یکی از کدهای بازیابی اضطراری خود را وارد کنید.'
                    : 'کد شش‌رقمی برنامه‌ی احراز هویت خود را وارد کنید.'
            }
        >
            <Head title="ورود دومرحله‌ای" />
            <Form
                {...store.form()}
                resetOnError
                className="s-form s-form--plain"
            >
                {({ processing, errors, clearErrors }) => (
                    <>
                        {recovery ? (
                            <Field
                                id="recovery_code"
                                label="کد بازیابی"
                                error={errors.recovery_code}
                            >
                                <TextInput
                                    id="recovery_code"
                                    name="recovery_code"
                                    required
                                    autoFocus
                                    autoComplete="off"
                                    dir="ltr"
                                    error={errors.recovery_code}
                                />
                            </Field>
                        ) : (
                            <Field
                                id="code"
                                label="کد ورود"
                                error={errors.code}
                            >
                                <TextInput
                                    id="code"
                                    name="code"
                                    inputMode="numeric"
                                    maxLength={6}
                                    required
                                    autoFocus
                                    autoComplete="one-time-code"
                                    dir="ltr"
                                    error={errors.code}
                                />
                            </Field>
                        )}
                        <button
                            type="submit"
                            className="s-btn s-btn--primary"
                            disabled={processing}
                        >
                            ادامه
                        </button>
                        <div className="s-auth__links">
                            <button
                                type="button"
                                className="s-linkbtn"
                                onClick={() => {
                                    setRecovery((value) => !value);
                                    clearErrors();
                                }}
                            >
                                {recovery
                                    ? 'ورود با کد برنامه‌ی احراز هویت'
                                    : 'ورود با کد بازیابی'}
                            </button>
                        </div>
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
