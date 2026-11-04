import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';
import type { ArticlePoll } from '@/types';

/** نظرسنجی خبر: قبل از رأی فقط گزینه‌ها؛ بعد از رأی (یا پایان نظرسنجی) نتیجه‌ی درصدی */
export function PollBox({ poll }: { poll: ArticlePoll }) {
    const { t, locale } = useTranslation();
    const form = useForm<{ option: number | null }>({ option: null });
    const showResults = poll.voted || poll.closed;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (form.data.option !== null) {
            form.post(`${localePrefix(locale)}/polls/${poll.id}/vote`, {
                preserveScroll: true,
            });
        }
    };

    return (
        <section className="s-poll" aria-labelledby={`poll-${poll.id}`}>
            <div className="s-poll__label">{t('poll.label')}</div>
            <h2 className="s-poll__question" id={`poll-${poll.id}`}>
                {poll.question}
            </h2>

            {showResults ? (
                <div>
                    <ul className="s-poll__results">
                        {poll.options.map((option) => (
                            <li key={option.id}>
                                <div className="s-poll__row">
                                    <span>{option.title}</span>
                                    <strong>
                                        {option.percent ?? 0}
                                        {locale === 'en' ? '%' : '٪'}
                                    </strong>
                                </div>
                                <div className="s-poll__bar" aria-hidden="true">
                                    <div
                                        className="s-poll__fill"
                                        style={{
                                            width: `${option.percent ?? 0}%`,
                                        }}
                                    />
                                </div>
                            </li>
                        ))}
                    </ul>
                    <p className="s-meta">
                        {t('poll.total', { n: poll.total })}
                        {poll.closed ? ` · ${t('poll.closed')}` : ''}
                    </p>
                </div>
            ) : (
                <form onSubmit={submit}>
                    <fieldset className="s-poll__fieldset">
                        <legend className="s-sr">{poll.question}</legend>
                        {poll.options.map((option) => (
                            <label className="s-poll__option" key={option.id}>
                                <input
                                    type="radio"
                                    name="option"
                                    value={option.id}
                                    checked={form.data.option === option.id}
                                    onChange={() =>
                                        form.setData('option', option.id)
                                    }
                                />
                                <span>{option.title}</span>
                            </label>
                        ))}
                    </fieldset>
                    {form.errors.option ? (
                        <p className="s-error" role="alert">
                            {form.errors.option}
                        </p>
                    ) : null}
                    <button
                        type="submit"
                        className="s-btn s-btn--primary"
                        disabled={form.processing || form.data.option === null}
                    >
                        {t('poll.vote')}
                    </button>
                </form>
            )}
        </section>
    );
}
