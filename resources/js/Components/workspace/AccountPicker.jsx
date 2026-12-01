import Spinner from '@/Components/Spinner';
import Dialog from '@/Components/ui/Dialog';
import { xsrfHeader } from '@/lib/http';
import { router } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useState } from 'react';

const UserIcon = (
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
        <circle cx="12" cy="8" r="4" /><path d="M4 21a8 8 0 0 1 16 0" />
    </svg>
);

const Check = (
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M5 12l5 5L20 7" /></svg>
);

export const GitHubIcon = (
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
        <path d="M9 19c-4.3 1.4-4.3-2.5-6-3m12 5v-3.5c0-1 .1-1.4-.5-2 2.8-.3 5.5-1.4 5.5-6a4.6 4.6 0 0 0-1.3-3.2 4.2 4.2 0 0 0-.1-3.2s-1.1-.3-3.5 1.3a12.3 12.3 0 0 0-6.2 0C6.5 2.8 5.4 3.1 5.4 3.1a4.2 4.2 0 0 0-.1 3.2A4.6 4.6 0 0 0 4 9.5c0 4.6 2.7 5.7 5.5 6-.6.6-.6 1.2-.5 2V21" />
    </svg>
);

/**
 * Conta deste projeto — do Claude (padrão) ou do GitHub (endpoint
 * projects.github-account). "Principal" segue a conta padrão.
 * Trocar com o terminal aberto sobe o `claude` de novo na conta nova
 * continuando a conversa; se ele está respondendo, pede confirmação.
 */
export default function AccountPicker({
    project, accounts, current, onSwitched,
    endpoint = 'projects.claude-account', reloadKey = 'claudeAccount',
    title = 'Conta do Claude neste projeto', primaryLabel = 'Principal', icon = UserIcon,
}) {
    const [open, setOpen] = useState(false);
    const [pending, setPending] = useState(undefined); // conta aguardando confirmação (busy)
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const primary = accounts.find((a) => a.is_primary);
    const effective = accounts.find((a) => a.id === current.effective_id);
    // Instância sem conta própria mostra a do projeto principal, não a padrão.
    const label = current.fixed_id
        ? effective?.name
        : current.inherited && effective
            ? `${effective.name} (do principal)`
            : `${primary?.name ?? primaryLabel}`;

    const assign = async (accountId, force = false) => {
        setBusy(true);
        setError(null);
        try {
            const response = await fetch(route(endpoint, project.id), {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ account_id: accountId, force }),
            });
            const json = await response.json().catch(() => ({}));

            if (response.status === 409) {
                setPending({ id: accountId });
                return;
            }
            if (!response.ok) throw new Error(json.message ?? `HTTP ${response.status}`);

            setPending(undefined);
            if (json.result === 'switched') onSwitched?.();
            router.reload({ only: [reloadKey] });
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    };

    const pick = (accountId) => {
        setOpen(false);
        if (accountId === current.fixed_id) return;
        assign(accountId);
    };

    const options = [
        { id: null, name: `${primaryLabel}${primary ? ` (${primary.name})` : ''}` },
        ...accounts.map((a) => ({ id: a.id, name: a.name })),
    ];

    return (
        <>
            <Popover.Root open={open} onOpenChange={setOpen}>
                <Popover.Trigger asChild>
                    <button type="button" className="account-chip" title={title} disabled={busy}>
                        {busy ? <Spinner /> : icon}
                        <span className="truncate-1">{label}</span>
                    </button>
                </Popover.Trigger>
                <Popover.Portal>
                    <Popover.Content side="bottom" align="end" sideOffset={6} className="flyout menu">
                        {options.map((o) => (
                            <button key={o.id ?? 'primary'} type="button" className="menu-item menu-item-row" onClick={() => pick(o.id)}>
                                <span className="menu-item-icon">{current.fixed_id === o.id ? Check : null}</span>
                                <span style={{ flex: 1 }}>{o.name}</span>
                            </button>
                        ))}
                    </Popover.Content>
                </Popover.Portal>
            </Popover.Root>

            {pending !== undefined && (
                <Dialog title="O Claude está respondendo" onClose={() => setPending(undefined)}>
                    <p className="dialog-body">Trocar agora interrompe a resposta. Ele volta na outra conta e continua a conversa.</p>
                    {error && <p className="form-error">{error}</p>}
                    <div className="dialog-actions">
                        <button type="button" className="btn btn-secondary" onClick={() => setPending(undefined)} disabled={busy}>Cancelar</button>
                        <button type="button" className="btn btn-primary" onClick={() => assign(pending.id, true)} disabled={busy}>
                            {busy ? <Spinner /> : 'Trocar agora'}
                        </button>
                    </div>
                </Dialog>
            )}
            {error && pending === undefined && <span className="form-error" style={{ fontSize: '12px' }}>{error}</span>}
        </>
    );
}
