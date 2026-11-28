// Ícones de linha (stroke = currentColor) usados nos pickers/menus.
const line = { fill: 'none', stroke: 'currentColor', strokeLinecap: 'round', strokeLinejoin: 'round' };

export const SearchIcon = ({ size = 13 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" {...line} strokeWidth="2"><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
);

export const ChevronDownIcon = ({ size = 10, style = { opacity: 0.65 } }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" {...line} strokeWidth="2.5" style={style}><path d="m6 9 6 6 6-6" /></svg>
);

export const CheckIcon = ({ size = 13, style }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" {...line} strokeWidth="2.5" style={style}><path d="M20 6 9 17l-5-5" /></svg>
);

export const PlusIcon = ({ size = 13 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" {...line} strokeWidth="2"><path d="M12 5v14M5 12h14" /></svg>
);

export const BranchIcon = ({ size = 12 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" {...line} strokeWidth="2">
        <line x1="6" y1="3" x2="6" y2="15" /><circle cx="18" cy="6" r="3" /><circle cx="6" cy="18" r="3" /><path d="M18 9a9 9 0 0 1-9 9" />
    </svg>
);
