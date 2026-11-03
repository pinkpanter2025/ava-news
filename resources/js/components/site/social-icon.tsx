import type { SocialLink } from '@/types';

/** مسیر آیکون‌های خطی آماده (۲۴×۲۴)؛ کلیدها با app/Support/SocialIcons.php یکی است */
const PATHS: Record<string, React.ReactNode> = {
    telegram: (
        <>
            <path d="M21 4 3 11l6 2 2 6 3-4 5 4z" />
            <path d="m9 13 8-6" />
        </>
    ),
    instagram: (
        <>
            <rect x="3" y="3" width="18" height="18" rx="5" />
            <circle cx="12" cy="12" r="4" />
            <circle cx="17.5" cy="6.5" r=".6" />
        </>
    ),
    x: <path d="M4 4l16 16M20 4 4 20" />,
    eitaa: (
        <>
            <circle cx="12" cy="12" r="9" />
            <path d="M8 12h8M12 8v8" />
        </>
    ),
    bale: (
        <>
            <path d="M4 5h16v11H9l-5 4z" />
            <path d="M8 10h8" />
        </>
    ),
    rubika: (
        <>
            <rect x="4" y="4" width="16" height="16" rx="4" />
            <path d="M9 15V9h4a2 2 0 0 1 0 4H9" />
        </>
    ),
    aparat: (
        <>
            <circle cx="12" cy="12" r="9" />
            <path d="m10 8 6 4-6 4z" />
        </>
    ),
    youtube: (
        <>
            <rect x="3" y="6" width="18" height="12" rx="4" />
            <path d="m10 9.5 5 2.5-5 2.5z" />
        </>
    ),
    linkedin: (
        <>
            <rect x="3" y="3" width="18" height="18" rx="3" />
            <path d="M8 10v6M8 7.5v.1M12 16v-6M12 13a3 3 0 0 1 6 0v3" />
        </>
    ),
    whatsapp: (
        <>
            <path d="M4 20l1.3-4A8 8 0 1 1 8 18.7z" />
            <path d="M9 9c0 3 3 6 6 6l1-2-2-1-1 .8c-1-.4-1.8-1.2-2.2-2.2L11.6 9l-1-2z" />
        </>
    ),
};

/** آیکون یک شبکه اجتماعی: آیکون آماده یا SVG سفارشی که سرور پاک‌سازی کرده است */
export function SocialIcon({ link }: { link: SocialLink }) {
    if (link.icon === 'custom' && link.icon_url) {
        return (
            <img
                src={link.icon_url}
                alt=""
                width={20}
                height={20}
                loading="lazy"
                className="s-social-icon s-social-icon--img"
            />
        );
    }

    return (
        <svg className="s-icon" viewBox="0 0 24 24" aria-hidden="true">
            {PATHS[link.icon] ?? <circle cx="12" cy="12" r="8" />}
        </svg>
    );
}
