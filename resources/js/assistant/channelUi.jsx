// Pedaços comuns das telas dos canais do assistente (WhatsApp, Telegram):
// interruptor, passo numerado e chip de copiar. Estilo .wa-* em app.css.
import { CheckIcon } from '@/Components/ui/icons';
import { useState } from 'react';

export function Switch({ checked, disabled, onChange, label }) {
    return (
        <label className="wa-switch" data-disabled={disabled ? '' : undefined}>
            <input type="checkbox" role="switch" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
            <span className="wa-switch-track" aria-hidden="true" />
            <span>{label}</span>
        </label>
    );
}

export function Step({ n, done, title, children }) {
    return (
        <li className="wa-step" data-done={done ? '' : undefined}>
            <span className="step-badge">{done ? <CheckIcon size={11} /> : n}</span>
            <div className="wa-step-body">
                <strong>{title}</strong>
                {children}
            </div>
        </li>
    );
}

export function CopyChip({ text }) {
    const [copied, setCopied] = useState(false);
    const copy = () =>
        navigator.clipboard?.writeText(text).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1500);
        });
    return (
        <button type="button" className="wa-chip" onClick={copy} title="Copiar">
            <code>{text}</code>
            <span className="wa-chip-hint">{copied ? 'copiado' : 'copiar'}</span>
        </button>
    );
}
