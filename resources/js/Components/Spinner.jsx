/**
 * Small inline spinner — matches Nocturne's accent color, sized to sit
 * next to button text. `size` in px.
 */
export default function Spinner({ size = 14, style = {} }) {
    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill="none"
            style={{ flex: 'none', animation: 'spin 0.7s linear infinite', ...style }}
        >
            <circle cx="12" cy="12" r="9" stroke="currentColor" strokeOpacity="0.25" strokeWidth="3" />
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
        </svg>
    );
}
