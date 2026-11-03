import { Eye, EyeOff } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';
import { useState } from 'react';

/** کارت مرکزی صفحه‌های ورود، ثبت‌نام و بازیابی رمز (داخل قالب سایت) */
export function AuthCard({
    title,
    description,
    children,
}: {
    title: string;
    description?: string;
    children: ReactNode;
}) {
    return (
        <div className="s-wrap s-auth">
            <div className="s-auth__card">
                <h1 className="s-auth__title">{title}</h1>
                {description ? (
                    <p className="s-auth__desc">{description}</p>
                ) : null}
                {children}
            </div>
        </div>
    );
}

/** یک فیلد فرم با برچسب و پیام خطا (دسترس‌پذیر: برچسب و خطا به فیلد وصل‌اند) */
export function Field({
    id,
    label,
    error,
    hint,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    hint?: string;
    children: ReactNode;
}) {
    return (
        <div className="s-form__cell">
            <label htmlFor={id} className="s-label">
                {label}
            </label>
            {children}
            {hint ? <span className="s-meta">{hint}</span> : null}
            {error ? (
                <p id={`${id}-error`} className="s-error" role="alert">
                    {error}
                </p>
            ) : null}
        </div>
    );
}

/** ورودی متنی با استایل سایت و اتصال خودکار پیام خطا */
export function TextInput({
    error,
    ...props
}: ComponentProps<'input'> & { error?: string; id: string }) {
    return (
        <input
            {...props}
            className="s-field"
            aria-invalid={error ? true : undefined}
            aria-describedby={error ? `${props.id}-error` : undefined}
        />
    );
}

/** ورودی رمز با دکمه‌ی نمایش/پنهان (انگلیسی‌نویسی چپ‌چین) */
export function PasswordField({
    error,
    ...props
}: Omit<ComponentProps<'input'>, 'type'> & { error?: string; id: string }) {
    const [visible, setVisible] = useState(false);

    return (
        <div className="s-passfield">
            <input
                {...props}
                type={visible ? 'text' : 'password'}
                dir="ltr"
                className="s-field"
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${props.id}-error` : undefined}
            />
            <button
                type="button"
                className="s-passfield__btn"
                onClick={() => setVisible((value) => !value)}
                aria-label={visible ? 'پنهان کردن رمز' : 'نمایش رمز'}
            >
                {visible ? (
                    <EyeOff className="s-icon" aria-hidden="true" />
                ) : (
                    <Eye className="s-icon" aria-hidden="true" />
                )}
            </button>
        </div>
    );
}

/** پیام وضعیت موفق (مثلاً «لینک بازیابی ارسال شد») */
export function StatusMessage({ children }: { children: ReactNode }) {
    return (
        <p className="s-status" role="status">
            {children}
        </p>
    );
}
