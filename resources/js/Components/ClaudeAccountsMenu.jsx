import AccountUsage from '@/Components/AccountUsage';
import Spinner from '@/Components/Spinner';
import { getJson, xsrfHeader } from '@/lib/http';
import { Link, router, usePage } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useState } from 'react';

const UserIcon = (
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
        <circle cx="12" cy="8" r="4" /><path d="M4 21a8 8 0 0 1 16 0" />
    </svg>
);

/** "19:30" hoje; "05/12 10:00" em outro dia (limite semanal). */
const hour = (iso) => {
    const d = new Date(iso);
    const time = d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
    return d.toDateString() === new Date().toDateString() ? time : `${d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' })} ${time}`;
};

// Status de login vem do agent-runner: null = fora do ar.
function loginText(a) {
    if (a.logged_in === null) return 'agent-runner fora do ar';
    if (!a.logged_in) return 'Sem login';
    return [a.email, a.organization].filter(Boolean).join(' · ') || 'Logada';
}

/**
 * Contas do Claude na barra do topo. O botão usa só a prop compartilhada
 * `claudeAccountsNav` (banco, barata); o painel busca o login de cada
 * conta no agent-runner quando abre. Login e remoção ficam em
 * Configurações, que tem o terminal de login.
 */
export default function ClaudeAccountsMenu() {
    const nav = usePage().props.claudeAccountsNav ?? [];
    const [open, setOpen] = useState(false);
    const [data, setData] = useState(null); // { accounts, auto_switch }
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(null);

    const primary = nav.find((a) => a.is_primary) ?? nav[0];
    const limited = nav.filter((a) => a.limited_until);

    const load = () => {
        setError(null);
        getJson(route('claude-accounts.index'))
            .then(setData)
            .catch((e) => setError(e.message));
    };

    const onOpenChange = (next) => {
        setOpen(next);
        if (next) load();
    };

    const makePrimary = async (account) => {
        setBusy(account.id);
        try {
            setData(await getJson(route('claude-accounts.primary', account.id), { method: 'POST', headers: xsrfHeader() }));
            router.reload({ only: ['claudeAccountsNav'] });
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(null);
        }
    };

    if (!primary) return null;

    return (
        <Popover.Root open={open} onOpenChange={onOpenChange}>
            <Popover.Trigger asChild>
                <button
                    type="button" className="account-chip topbar-accounts"
                    title={limited.length ? `Contas do Claude — ${limited.map((a) => a.name).join(', ')} no limite` : 'Contas do Claude'}
                >
                    {UserIcon}
                    <span className="truncate-1">{primary.name}</span>
                    {nav.length > 1 && <span className="topbar-accounts-count">{nav.length}</span>}
                    {limited.length > 0 && <span className="topbar-accounts-alert" aria-label="Conta no limite" />}
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="end" sideOffset={8} collisionPadding={12} className="flyout accounts-panel">
                    <div className="flyout-head">
                        <span className="flyout-title">Contas do Claude</span>
                    </div>

                    <div className="flyout-body">
                        {error && <p className="form-error" style={{ margin: '4px 8px' }}>{error}</p>}
                        {!data && !error && <div style={{ padding: '14px', display: 'flex', justifyContent: 'center' }}><Spinner /></div>}
                        {data?.accounts.map((a) => (
                            <div key={a.id} className="accounts-row">
                                <span className="status-dot" data-status={a.logged_in ? 'idle' : 'stopped'} title={loginText(a)} />
                                <span className="accounts-row-text">
                                    <span className="row" style={{ gap: '6px' }}>
                                        <span className="truncate-1" style={{ fontWeight: 500 }}>{a.name}</span>
                                        {a.is_primary && <span className="tag tag-accent">Principal</span>}
                                        {a.limited_until && <span className="tag tag-neutral" title="Bateu no limite de uso">No limite até {hour(a.limited_until)}</span>}
                                    </span>
                                    <span className="muted truncate-1" style={{ fontSize: '12px' }}>
                                        {loginText(a)}
                                        {a.projects_count > 0 && ` · ${a.projects_count} ${a.projects_count === 1 ? 'espaço' : 'espaços'}`}
                                    </span>
                                    <AccountUsage usage={a.usage} />
                                </span>
                                {a.logged_in === false && (
                                    <Link href={route('settings.index')} className="btn btn-primary btn-sm" onClick={() => setOpen(false)}>Entrar</Link>
                                )}
                                {a.logged_in && !a.is_primary && (
                                    <button type="button" className="btn btn-secondary btn-sm" disabled={busy === a.id} onClick={() => makePrimary(a)}>
                                        {busy === a.id ? <Spinner /> : 'Tornar principal'}
                                    </button>
                                )}
                            </div>
                        ))}
                    </div>

                    <Link href={route('settings.index')} className="flyout-foot" onClick={() => setOpen(false)}>
                        Configurações →
                    </Link>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
