import { spaceColor } from './spaces';

export default function SpaceAvatar({ name, size = 20 }) {
    const color = spaceColor(name);

    return (
        <span
            className="space-avatar"
            style={{ width: size, height: size, fontSize: Math.round(size * 0.52), color, background: `color-mix(in srgb, ${color} 16%, transparent)`, borderColor: `color-mix(in srgb, ${color} 40%, transparent)` }}
            aria-hidden="true"
        >
            {(name || '?').trim().charAt(0).toUpperCase()}
        </span>
    );
}
