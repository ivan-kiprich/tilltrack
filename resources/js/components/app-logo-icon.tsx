import { useId } from 'react';
import type { SVGAttributes } from 'react';

/**
 * TillTrack app icon (source: till-track-icon.svg, also public/favicon.svg).
 * Full-color artwork: it ignores fill/text color classes, size it with width/height classes.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    const id = `logo${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const background = `${id}-bg`;
    const foreground = `${id}-fg`;
    const fg = `url(#${foreground})`;

    return (
        <svg
            {...props}
            viewBox="0 0 512 512"
            xmlns="http://www.w3.org/2000/svg"
        >
            <defs>
                <linearGradient
                    id={background}
                    x1="0%"
                    y1="0%"
                    x2="100%"
                    y2="100%"
                >
                    <stop offset="0%" stopColor="#002366" />
                    <stop offset="100%" stopColor="#0a1931" />
                </linearGradient>
                <linearGradient
                    id={foreground}
                    x1="0%"
                    y1="100%"
                    x2="100%"
                    y2="0%"
                >
                    <stop offset="0%" stopColor="#248f4d" />
                    <stop offset="100%" stopColor="#55c975" />
                </linearGradient>
            </defs>

            <rect
                width="512"
                height="512"
                rx="115"
                fill={`url(#${background})`}
            />

            <path
                d="M 142 260 L 142 150 C 142 134 156 134 156 150 L 156 168 L 166 168 L 166 146 C 166 138 172 134 180 134 L 222 134 C 230 134 236 138 236 146 L 236 226 L 200 260 Z"
                fill={fg}
            />
            <rect x="178" y="154" width="38" height="8" rx="4" fill="#0a1931" />
            <rect x="178" y="172" width="28" height="8" rx="4" fill="#0a1931" />
            <rect x="178" y="190" width="18" height="8" rx="4" fill="#0a1931" />

            <path d="M 218 260 L 218 242 L 244 218 L 244 260 Z" fill={fg} />
            <path d="M 258 260 L 258 214 L 284 238 L 284 260 Z" fill={fg} />
            <path d="M 298 260 L 298 228 L 324 202 L 324 260 Z" fill={fg} />
            <path
                d="M 298 196 L 298 152 C 298 148 302 144 306 144 L 316 144 C 320 144 324 148 324 152 L 324 170 Z"
                fill={fg}
            />

            <path
                d="M 102 276 L 136 224 L 152 224 L 124 268 L 388 268 L 360 224 L 376 224 L 410 276 Z"
                fill={fg}
            />
            <rect x="102" y="274" width="308" height="92" rx="14" fill={fg} />
            <rect
                x="120"
                y="290"
                width="272"
                height="60"
                rx="6"
                fill="#0a1931"
            />
            <path
                d="M 230 316 L 230 322 C 230 328 234 332 240 332 L 272 332 C 278 332 282 328 282 322 L 282 316"
                fill="none"
                stroke={fg}
                strokeWidth="10"
                strokeLinecap="round"
            />

            <path
                d="M 176 268 L 242 204 L 284 244 L 366 164"
                fill="none"
                stroke="#0a1931"
                strokeWidth="34"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
            <path
                d="M 176 268 L 242 204 L 284 244 L 366 164"
                fill="none"
                stroke={fg}
                strokeWidth="20"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
            <polygon points="396,134 334,148 382,196" fill={fg} />
        </svg>
    );
}
