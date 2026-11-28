// Mesmo desenho de public/favicon.svg: mostrador de painel.
export default function Logo({ size = 20 }) {
    return (
        <svg width={size} height={size} viewBox="0 0 32 32" aria-label="Cockpit" role="img" style={{ flex: 'none' }}>
            <defs>
                <linearGradient id="cockpit-logo-g" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#5b9df5" />
                    <stop offset="1" stopColor="#2459b8" />
                </linearGradient>
            </defs>
            <rect width="32" height="32" rx="8" fill="url(#cockpit-logo-g)" />
            <path d="M9.1 23.8A9 9 0 1 1 22.9 23.8" fill="none" stroke="#fff" strokeWidth="2.4" strokeLinecap="round" />
            <path d="M16 18L20.5 12.6" stroke="#fff" strokeWidth="2.4" strokeLinecap="round" />
            <circle cx="16" cy="18" r="2.2" fill="#fff" />
        </svg>
    );
}
