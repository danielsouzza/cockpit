/** Ícones do chat (traço, 16px, currentColor). */
const I = ({ children, size = 16, ...props }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" {...props}>
        {children}
    </svg>
);

export const IconPlus = (p) => <I {...p}><path d="M12 5v14M5 12h14" /></I>;
export const IconSlash = (p) => <I {...p}><rect x="3" y="3" width="18" height="18" rx="3" /><path d="M14.5 7l-5 10" /></I>;
export const IconSend = (p) => <I {...p}><path d="M12 19V5M5 12l7-7 7 7" /></I>;
export const IconStop = (p) => <I {...p}><rect x="7" y="7" width="10" height="10" rx="1.5" fill="currentColor" /></I>;
export const IconMic = (p) => <I {...p}><rect x="9" y="3" width="6" height="11" rx="3" /><path d="M5 11a7 7 0 0 0 14 0M12 18v3" /></I>;
export const IconHand = (p) => <I {...p}><path d="M18 11V6a2 2 0 0 0-4 0M14 10V4a2 2 0 0 0-4 0v2M10 10.5V6a2 2 0 0 0-4 0v8" /><path d="M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.9-6-2.4l-3.6-3.6a2 2 0 0 1 2.8-2.8L7 15" /></I>;
export const IconCode = (p) => <I {...p}><path d="M16 18l6-6-6-6M8 6l-6 6 6 6" /></I>;
export const IconPlan = (p) => <I {...p}><path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01" /></I>;
export const IconBolt = (p) => <I {...p}><path d="M13 2L4 14h7l-1 8 9-12h-7l1-8z" /></I>;
export const IconBrain = (p) => <I {...p}><path d="M9.5 2A2.5 2.5 0 0 0 7 4.5v.2A3 3 0 0 0 4.5 9a3 3 0 0 0 .4 5A3 3 0 0 0 9 18.5V20a2 2 0 0 0 3 1.7M14.5 2A2.5 2.5 0 0 1 17 4.5v.2A3 3 0 0 1 19.5 9a3 3 0 0 1-.4 5A3 3 0 0 1 15 18.5V20a2 2 0 0 1-3 1.7V4" /></I>;
export const IconRocket = (p) => <I {...p}><path d="M4.5 16.5c-1.5 1.3-2 5-2 5s3.7-.5 5-2c.7-.8.7-2.1-.1-2.9a2.2 2.2 0 0 0-2.9-.1z" /><path d="M12 15l-3-3a22 22 0 0 1 2-3.9A12.9 12.9 0 0 1 22 2c0 2.7-.8 7.5-6 11a22 22 0 0 1-4 2z" /><path d="M9 12H4s.6-3 2-4c1.6-1.1 5 0 5 0M12 15v5s3-.6 4-2c1.1-1.6 0-5 0-5" /></I>;
export const IconFile = (p) => <I {...p}><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" /><path d="M14 3v5h5" /></I>;
export const IconAt = (p) => <I {...p}><circle cx="12" cy="12" r="4" /><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8" /></I>;
export const IconClose = (p) => <I {...p}><path d="M18 6L6 18M6 6l12 12" /></I>;
export const IconHistory = (p) => <I {...p}><path d="M3 12a9 9 0 1 0 3-6.7L3 8" /><path d="M3 3v5h5M12 7v5l3 2" /></I>;
export const IconNew = (p) => <I {...p}><path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z" /></I>;
export const IconRewind = (p) => <I {...p}><path d="M11 19l-9-7 9-7v14zM22 19l-9-7 9-7v14z" /></I>;
export const IconCopy = (p) => <I {...p}><rect x="9" y="9" width="12" height="12" rx="2" /><path d="M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1" /></I>;
export const IconCheck = (p) => <I {...p}><path d="M5 12l5 5L20 7" /></I>;
export const IconChevron = (p) => <I {...p}><path d="M9 6l6 6-6 6" /></I>;
export const IconBack = (p) => <I {...p}><path d="M15 18l-6-6 6-6" /></I>;
export const IconTerminal = (p) => <I {...p}><path d="M4 17l6-6-6-6M12 19h8" /></I>;
