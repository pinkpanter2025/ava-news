import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { store } from '@/routes/register';

type Props = {
    passwordRules: string;
    captchaEnabled: boolean;
};

// آدرس تصویر کپچای ثبت‌نام؛ هر درخواست کد تازه می‌سازد
const CAPTCHA_URL = '/captcha/register';

export default function Register({ passwordRules, captchaEnabled }: Props) {
    // با تغییر این عدد مرورگر تصویر و کد تازه می‌گیرد (دکمه «کد جدید» و بعد از هر تلاش)
    const [captchaVersion, setCaptchaVersion] = useState(() => Date.now());
    const refreshCaptcha = () => setCaptchaVersion(Date.now());

    return (
        <>
            <Head title="Register" />
            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                onFinish={refreshCaptcha}
                disableWhileProcessing
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    type="text"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="name"
                                    name="name"
                                    placeholder="Full name"
                                />
                                <InputError
                                    message={errors.name}
                                    className="mt-2"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="username">Username</Label>
                                <Input
                                    id="username"
                                    type="text"
                                    required
                                    tabIndex={2}
                                    autoComplete="username"
                                    name="username"
                                    placeholder="letters, numbers, dot, underscore (3-30)"
                                    minLength={3}
                                    maxLength={30}
                                    pattern="[A-Za-z0-9._]{3,30}"
                                    dir="ltr"
                                />
                                <InputError message={errors.username} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    tabIndex={3}
                                    autoComplete="email"
                                    name="email"
                                    placeholder="email@example.com"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <PasswordInput
                                    id="password"
                                    required
                                    tabIndex={4}
                                    autoComplete="new-password"
                                    name="password"
                                    placeholder="Password"
                                    passwordrules={passwordRules}
                                />
                                <InputError message={errors.password} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">
                                    Confirm password
                                </Label>
                                <PasswordInput
                                    id="password_confirmation"
                                    required
                                    tabIndex={5}
                                    autoComplete="new-password"
                                    name="password_confirmation"
                                    placeholder="Confirm password"
                                    passwordrules={passwordRules}
                                />
                                <InputError
                                    message={errors.password_confirmation}
                                />
                            </div>

                            {captchaEnabled && (
                                <div className="grid gap-2">
                                    <Label htmlFor="captcha">
                                        Security code
                                    </Label>
                                    <div className="flex items-center gap-3">
                                        <img
                                            src={`${CAPTCHA_URL}?v=${captchaVersion}`}
                                            alt="Security code"
                                            width={170}
                                            height={56}
                                            className="rounded border"
                                        />
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={refreshCaptcha}
                                        >
                                            New code
                                        </Button>
                                    </div>
                                    <Input
                                        id="captcha"
                                        type="text"
                                        inputMode="numeric"
                                        required
                                        tabIndex={6}
                                        autoComplete="off"
                                        name="captcha"
                                        placeholder="Enter the digits above"
                                        dir="ltr"
                                    />
                                    <InputError message={errors.captcha} />
                                </div>
                            )}

                            <Button
                                type="submit"
                                className="mt-2 w-full"
                                tabIndex={7}
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                Create account
                            </Button>
                        </div>

                        <div className="text-center text-sm text-muted-foreground">
                            Already have an account?{' '}
                            <TextLink href={login()} tabIndex={8}>
                                Log in
                            </TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

Register.layout = {
    title: 'Create an account',
    description: 'Enter your details below to create your account',
};
