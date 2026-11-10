import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Pause, Play } from 'lucide-react';
import { useEffect, useState } from 'react';
import { NewsImage } from '@/components/site/news-card';
import { useTranslation } from '@/hooks/use-translation';
import type { NewsCard } from '@/types';

const AUTOPLAY_MS = 6000;

/**
 * اسلایدر صفحه اصلی: خودکار می‌چرخد ولی با نگه داشتن نشانگر/فوکوس می‌ایستد،
 * دکمه‌ی توقف دارد و با «کاهش حرکت» اصلاً خودکار نمی‌چرخد.
 * فقط اسلاید اول فوراً بارگذاری می‌شود؛ بقیه تنبل.
 */
export function HeroSlider({ slides }: { slides: NewsCard[] }) {
    const { t, locale, dir } = useTranslation();
    const [index, setIndex] = useState(0);
    const [paused, setPaused] = useState(false);
    const [userStopped, setUserStopped] = useState(false);
    const [reducedMotion, setReducedMotion] = useState(false);
    const count = slides.length;

    useEffect(() => {
        setReducedMotion(
            window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        );
    }, []);

    const running = count > 1 && !paused && !userStopped && !reducedMotion;

    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = window.setInterval(
            () => setIndex((value) => (value + 1) % count),
            AUTOPLAY_MS,
        );

        return () => window.clearInterval(timer);
    }, [running, count]);

    if (count === 0) {
        return null;
    }

    const go = (step: number) =>
        setIndex((value) => (value + step + count) % count);
    const number = (value: number) =>
        locale === 'fa' ? value.toLocaleString('fa-IR') : String(value);
    // در راست‌چین «بعدی» به سمت چپ است
    const PrevIcon = dir === 'rtl' ? ChevronRight : ChevronLeft;
    const NextIcon = dir === 'rtl' ? ChevronLeft : ChevronRight;

    return (
        <section
            className="s-hero"
            aria-roledescription="carousel"
            aria-label={t('slider.aria')}
            onMouseEnter={() => setPaused(true)}
            onMouseLeave={() => setPaused(false)}
            onFocus={() => setPaused(true)}
            onBlur={() => setPaused(false)}
        >
            {slides.map((slide, position) => (
                <div
                    key={slide.id}
                    className="s-hero__slide"
                    role="group"
                    aria-roledescription="slide"
                    aria-label={`${number(position + 1)} / ${number(count)}`}
                    hidden={position !== index}
                >
                    <NewsImage
                        news={slide}
                        ratio="16 / 9"
                        size="large"
                        priority={position === 0}
                    />
                    <div className="s-hero__caption">
                        {slide.breaking ? (
                            <span className="s-badge s-badge--inline">
                                {t('breaking.label')}
                            </span>
                        ) : slide.category ? (
                            <span className="s-hero__cat">
                                {slide.category.name}
                            </span>
                        ) : null}
                        {slide.kicker ? (
                            <span className="s-hero__kicker">
                                {slide.kicker}
                            </span>
                        ) : null}
                        <h2 className="s-hero__title">
                            <Link href={slide.url} className="s-hero__link">
                                {slide.title}
                            </Link>
                        </h2>
                        {slide.lead ? (
                            <p className="s-hero__lead">{slide.lead}</p>
                        ) : null}
                    </div>
                </div>
            ))}

            {count > 1 ? (
                <div className="s-hero__controls">
                    <button
                        type="button"
                        className="s-hero__btn"
                        onClick={() => go(-1)}
                        aria-label={t('slider.prev')}
                    >
                        <PrevIcon className="s-icon" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        className="s-hero__btn"
                        onClick={() => go(1)}
                        aria-label={t('slider.next')}
                    >
                        <NextIcon className="s-icon" aria-hidden="true" />
                    </button>
                    {!reducedMotion ? (
                        <button
                            type="button"
                            className="s-hero__btn"
                            onClick={() => setUserStopped((value) => !value)}
                            aria-label={
                                userStopped
                                    ? t('slider.play')
                                    : t('slider.pause')
                            }
                        >
                            {userStopped ? (
                                <Play className="s-icon" aria-hidden="true" />
                            ) : (
                                <Pause className="s-icon" aria-hidden="true" />
                            )}
                        </button>
                    ) : null}
                    <div className="s-hero__dots">
                        {slides.map((slide, position) => (
                            <button
                                type="button"
                                key={slide.id}
                                className={`s-dot ${position === index ? 's-dot--on' : ''}`}
                                aria-label={t('slider.dot', {
                                    n: number(position + 1),
                                })}
                                aria-current={position === index}
                                onClick={() => setIndex(position)}
                            />
                        ))}
                    </div>
                </div>
            ) : null}
        </section>
    );
}
