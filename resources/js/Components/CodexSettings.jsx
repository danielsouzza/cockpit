import { getJson, xsrfHeader } from '@/lib/http';
import { useEffect, useState } from 'react';

export default function CodexSettings() {
    const [accounts, setAccounts] = useState([]);
    const [name, setName] = useState('');
    const [key, setKey] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const hasLogin = accounts.some((account) => account.login);

    useEffect(() => {
        if (busy) return undefined;
        const controller = new AbortController();
        const refresh = () => getJson(route('settings.codex'), { signal: controller.signal })
            .then((result) => { if (!controller.signal.aborted) setAccounts(result.accounts); })
            .catch((failure) => { if (!controller.signal.aborted) setError(failure.message); });
        refresh();
        const timer = hasLogin ? setInterval(refresh, 2500) : undefined;
        return () => {
            controller.abort();
            clearInterval(timer);
        };
    }, [hasLogin, busy]);

    async function update(action, account) {
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            const result = await getJson(account ? route('settings.codex.update', account) : route('settings.codex.store'), {
                method: account ? 'PUT' : 'POST',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ action, name, key: action === 'api' ? key.trim() : null }),
            });
            setAccounts(result.accounts);
            if (!account) {
                setName('');
                setKey('');
            }
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <section className="card stack" style={{ padding: '18px', gap: '12px' }}>
            <h2 className="font-semibold">Codex</h2>
            {accounts.map((account) => (
                <div key={account.id} className="stack" style={{ gap: '6px' }}>
                    <div className="flex flex-wrap items-center gap-2">
                        <strong>{account.name}</strong>
                        {account.revoked && <span className="text-muted">Conexão revogada</span>}
                        {account.connected ? (
                            <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => update('logout', account.id)}>Revogar conexão</button>
                        ) : account.login ? (
                            <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => update('cancel', account.id)}>Cancelar login</button>
                        ) : !account.revoked && (
                            <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => update('login', account.id)}>Entrar com ChatGPT</button>
                        )}
                    </div>
                    {account.login && <p>Abra <a className="underline" href={account.login.url} target="_blank" rel="noreferrer">o login do ChatGPT</a> e informe o código <code>{account.login.code}</code>.</p>}
                    {account.error && <p role="status">{account.error}</p>}
                </div>
            ))}
            <form className="stack" style={{ gap: '8px' }} onSubmit={(event) => {
                event.preventDefault();
                if (name.trim()) update(key.trim() ? 'api' : 'login');
            }}>
                <label className="stack">Nome da conta
                    <input className="input" maxLength={80} value={name} onChange={(event) => setName(event.target.value)} required />
                </label>
                <label className="stack">Chave de API
                    <input className="input" type="password" autoComplete="off" maxLength={512} value={key} onChange={(event) => setKey(event.target.value)} />
                </label>
                <div><button type="submit" className="btn btn-primary btn-sm" disabled={busy || !name.trim()}>
                    {key.trim() ? 'Conectar com chave de API' : 'Conectar com ChatGPT'}
                </button></div>
            </form>
            {error && <p role="alert" className="text-sm text-red-500">{error}</p>}
        </section>
    );
}
