// Mesmo desenho de public/favicon.svg: terminais empilhados, o da frente ativo.
export default function Logo({ size = 20 }) {
    return (
        <svg width={size} height={size} viewBox="0 0 32 32" aria-label="Cockpit" role="img" style={{ flex: 'none' }}>
            <defs>
                <linearGradient id="cockpit-logo-g" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#2a313d" />
                    <stop offset="1" stopColor="#12161d" />
                </linearGradient>
            </defs>
            <rect width="32" height="32" rx="8" fill="url(#cockpit-logo-g)" />
            <path d="M12 8.5h11.5a2.5 2.5 0 0 1 2.5 2.5v8" fill="none" stroke="#e8edf5" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" opacity=".5" />
            <rect x="6" y="12" width="16" height="12.5" rx="2.5" fill="#5b9df5" />
            <path d="M9.6 16.4l2.6 2.6-2.6 2.6M14.2 21.6h3.4" fill="none" stroke="#12161d" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}
