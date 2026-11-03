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
}: {
    scope: 'comment' | 'contact';
    value: string;
    onChange: (value: string) => void;
    error?: string;
    id: string;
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
                    src={`/captcha/${scope}?v=${stamp}`}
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
                    value={value}
                    placeholder={t('comments.captcha_hint')}
                    onChange={(event) => onChange(event.target.value)}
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
