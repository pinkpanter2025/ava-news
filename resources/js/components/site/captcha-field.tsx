import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from '@/hooks/use-translation';

/**
 * کپچای تصویری داخلی (بدون سرویس بیرونی): تصویر از /captcha/{scope} می‌آید و با هر بار درخواست کد تازه می‌سازد.
 * آدرس تصویر با پارامتر زمان عوض می‌شود تا مرورگر نسخه‌ی قدیمی را نشان ندهد.
 */
export function CaptchaField({
    scope,
    value,
    onChange,
    error,
    id,
    name,
    version = 0,
}: {
    scope: 'comment' | 'contact' | 'login' | 'forgot' | 'newsletter';
    /** حالت کنترل‌شده (useForm)؛ برای فرم ساده‌ی <Form> به‌جایش name بدهید */
    value?: string;
    onChange?: (value: string) => void;
    error?: string;
    id: string;
    name?: string;
    /** با هر ارسال فرم یکی زیاد شود تا تصویر (و کد) تازه گرفته شود؛ کد قبلی یک‌بارمصرف بوده است */
    version?: number;
}) {
    const { t } = useTranslation();
    const [stamp, setStamp] = useState(0);

    return (
        <div className="s-captcha">
            <label htmlFor={id} className="s-label">
                {t('comments.captcha')}
            </label>
            <div className="s-captcha__row">
                <img
                    src={`/captcha/${scope}?v=${stamp}-${version}`}
                    alt={t('comments.captcha_hint')}
                    width={160}
                    height={48}
                    className="s-captcha__img"
                />
                <button
                    type="button"
                    className="s-iconbtn"
                    onClick={() => setStamp((current) => current + 1)}
                    aria-label={t('comments.captcha_new')}
                >
                    <RefreshCw className="s-icon" aria-hidden="true" />
                </button>
                <input
                    id={id}
                    className="s-field s-captcha__input"
                    inputMode="numeric"
                    autoComplete="off"
                    maxLength={10}
                    name={name}
                    value={onChange ? value : undefined}
                    placeholder={t('comments.captcha_hint')}
                    onChange={
                        onChange
                            ? (event) => onChange(event.target.value)
                            : undefined
                    }
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${id}-error` : undefined}
                />
            </div>
            {error ? (
                <p id={`${id}-error`} className="s-error" role="alert">
                    {error}
                </p>
            ) : null}
        </div>
    );
}
