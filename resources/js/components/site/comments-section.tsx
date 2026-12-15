import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { CaptchaField } from '@/components/site/captcha-field';
import { SectionHeading } from '@/components/site/section-heading';
import { useTranslation } from '@/hooks/use-translation';
import { localePrefix } from '@/lib/site';
import type { ArticleComment } from '@/types';

type Thread = ArticleComment & { replies: ArticleComment[] };

function CommentBox({ comment }: { comment: ArticleComment }) {
    return (
        <div className={`s-comment ${comment.staff ? 's-comment--staff' : ''}`}>
            <div className="s-comment__head">
                <strong>{comment.name}</strong>
                <span className="s-meta">{comment.date}</span>
            </div>
            {/* متن نظر ساده است و React آن را escape می‌کند؛ خط جدید با CSS حفظ می‌شود */}
            <p className="s-comment__body">{comment.body}</p>
        </div>
    );
}

/** نظرهای تأییدشده با پاسخ «آوا نیوز» و فرم ارسال (مهمان با کپچا، عضو بدون کپچا) */
export function CommentsSection({
    newsId,
    comments,
    captcha,
}: {
    newsId: number;
    comments: Thread[];
    captcha: boolean;
}) {
    const { t, locale } = useTranslation();
    const { auth } = usePage().props;
    const member = auth.user !== null && auth.user !== undefined;
    const form = useForm({
        name: '',
        email: '',
        body: '',
        website: '',
        captcha: '',
    });

    const count = comments.reduce(
        (sum, thread) => sum + 1 + thread.replies.length,
        0,
    );
    const number = locale === 'fa' ? count.toLocaleString('fa-IR') : count;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${localePrefix(locale)}/news/${newsId}/comments`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <section aria-labelledby="comments-title" id="comments">
            <SectionHeading
                title={
                    <span id="comments-title">
                        {t('comments.title')} ({number})
                    </span>
                }
            />

            {comments.length === 0 ? (
                <p className="s-meta">{t('comments.empty')}</p>
            ) : (
                <div className="s-comments">
                    {comments.map((thread) => (
                        <div key={thread.id}>
                            <CommentBox comment={thread} />
                            {thread.replies.map((reply) => (
                                <div
                                    className="s-comment__reply"
                                    key={reply.id}
                                >
                                    <CommentBox comment={reply} />
                                </div>
                            ))}
                        </div>
                    ))}
                </div>
            )}

            <form className="s-form" onSubmit={submit} noValidate>
                <strong>{t('comments.send_title')}</strong>

                {!member ? (
                    <div className="s-form__pair">
                        <div className="s-form__cell">
                            <label htmlFor="c-name" className="s-label">
                                {t('comments.name')}
                            </label>
                            <input
                                id="c-name"
                                className="s-field"
                                maxLength={60}
                                autoComplete="name"
                                placeholder={t('comments.name_hint')}
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                aria-invalid={
                                    form.errors.name ? true : undefined
                                }
                            />
                            {form.errors.name ? (
                                <p className="s-error" role="alert">
                                    {form.errors.name}
                                </p>
                            ) : null}
                        </div>
                        <div className="s-form__cell">
                            <label htmlFor="c-email" className="s-label">
                                {t('comments.email')}
                            </label>
                            <input
                                id="c-email"
                                type="email"
                                className="s-field"
                                maxLength={120}
                                autoComplete="email"
                                placeholder={t('comments.email_hint')}
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                                aria-invalid={
                                    form.errors.email ? true : undefined
                                }
                            />
                            {form.errors.email ? (
                                <p className="s-error" role="alert">
                                    {form.errors.email}
                                </p>
                            ) : null}
                        </div>
                    </div>
                ) : null}

                <div className="s-form__cell">
                    <label htmlFor="c-body" className="s-label">
                        {t('comments.body')}
                    </label>
                    <textarea
                        id="c-body"
                        className="s-field s-field--area"
                        maxLength={2000}
                        value={form.data.body}
                        onChange={(event) =>
                            form.setData('body', event.target.value)
                        }
                        aria-invalid={form.errors.body ? true : undefined}
                        aria-describedby={
                            form.errors.body ? 'c-body-error' : undefined
                        }
                    />
                    {form.errors.body ? (
                        <p id="c-body-error" className="s-error" role="alert">
                            {form.errors.body}
                        </p>
                    ) : null}
                </div>

                {/* تله‌ی ربات: برای کاربر دیده نمی‌شود و نباید پر شود */}
                <div className="s-hp" aria-hidden="true">
                    <label htmlFor="c-website">Website</label>
                    <input
                        id="c-website"
                        tabIndex={-1}
                        autoComplete="off"
                        value={form.data.website}
                        onChange={(event) =>
                            form.setData('website', event.target.value)
                        }
                    />
                </div>

                {captcha ? (
                    <CaptchaField
                        id="c-captcha"
                        scope="comment"
                        value={form.data.captcha}
                        onChange={(value) => form.setData('captcha', value)}
                        error={form.errors.captcha}
                    />
                ) : null}

                <div className="s-form__actions">
                    <button
                        type="submit"
                        className="s-btn s-btn--primary"
                        disabled={form.processing}
                    >
                        {t('comments.submit')}
                    </button>
                </div>

                <p className="s-status" role="status">
                    {form.recentlySuccessful ? t('comments.sent') : ''}
                </p>
                <span className="s-meta">{t('comments.note')}</span>
            </form>
        </section>
    );
}
