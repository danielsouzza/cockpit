import { getJson, xsrfHeader } from '@/lib/http';
import { useEffect, useState } from 'react';

export default function OpenCodeSettings() {
    const [configured, setConfigured] = useState(null);
    const [key, setKey] = useState('');
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        const controller = new AbortController();
        getJson(route('settings.opencode'), { signal: controller.signal })
            .then((result) => setConfigured(result.configured))
            .catch((failure) => {
                if (!controller.signal.aborted) setError(failure.message);
            });
        return () => controller.abort();
    }, []);

    const update = async (value) => {
        if (busy) return;
        setBusy(true);
        setNotice('');
        setError('');
        try {
            const result = await getJson(route('settings.opencode.update'), {
                method: 'PUT',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ key: value }),
            });
            setConfigured(result.configured);
            setKey('');
            setNotice(result.configured ? 'Chave salva. Reabra o chat OpenCode para atualizar os modelos.' : 'Chave removida.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="card" style={{ padding: '18px' }}>
            <form className="stack" style={{ gap: '12px' }} onSubmit={(event) => {
                event.preventDefault();
                if (key.trim()) update(key.trim());
            }}>
                <div>
                    <h2 className="font-semibold">OpenCode</h2>
                    <p className="text-muted">A chave ativa a aba OpenCode nos projetos. O Claude é o agente padrão. Crie a chave no <a className="underline" href="https://opencode.ai/console" target="_blank" rel="noreferrer">OpenCode Console</a>.</p>
                </div>
                <label className="stack" style={{ gap: '6px' }}>
                    Chave de API
                    <input
                        className="input"
                        type="password"
                        autoComplete="off"
                        maxLength={512}
                        value={key}
                        disabled={busy}
                        placeholder={configured ? 'Digite uma nova chave para substituir' : 'Cole a chave de API'}
                        onChange={(event) => setKey(event.target.value)}
                    />
                </label>
                <div className="flex flex-wrap items-center gap-2">
                    <button type="submit" className="btn btn-primary btn-sm" disabled={busy || !key.trim()}>
                        {busy ? 'Aguarde…' : 'Salvar chave'}
                    </button>
                    {configured && <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => update(null)}>Remover chave</button>}
                    {configured !== null && <span className="text-muted text-sm">{configured ? 'Chave configurada' : 'Sem chave configurada'}</span>}
                </div>
                {notice && <p role="status" className="text-sm">{notice}</p>}
                {error && <p role="alert" className="text-sm text-red-500">{error}</p>}
            </form>
        </section>
    );
}
