import Spinner from '@/Components/Spinner';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import Dialog from '@/Components/ui/Dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

// Texto/placeholder por driver — ClickUp alimenta quadros de tarefa,
// GitHub é só o login do editor embutido (criar PR pelo VS Code).
const DRIVER_HINTS = {
    clickup: {
        body: 'Alimenta os quadros de tarefa. Só a credencial fica aqui — qual lista alimenta qual espaço você escolhe dentro de cada espaço, depois de conectar.',
        placeholder: 'pk_...',
    },
    github: {
        body: (
            <>
                Vira o login do GitHub dentro do editor (code-server) — é o que o VS Code usa pra criar PR. Crie um{' '}
                <a href="https://github.com/settings/tokens/new?scopes=repo,read:org,read:user,user:email,workflow&description=Cockpit"
                   target="_blank" rel="noreferrer">
                    token clássico
                </a>{' '}
                com <code>repo</code>, <code>read:org</code>, <code>read:user</code>, <code>user:email</code> e{' '}
                <code>workflow</code>. Salvar reinicia o editor (abas abertas reconectam).
                {' '}Dá pra conectar mais de uma conta (pessoal, trabalho): cada espaço escolhe a sua no terminal, e o editor usa a padrão.
            </>
        ),
        placeholder: 'ghp_...',
    },
    elevenlabs: {
        body: (
            <>
                Voz do assistente. Opcional: sem ela, ele fala com a voz do navegador. Crie uma{' '}
                <a href="https://elevenlabs.io/app/settings/api-keys" target="_blank" rel="noreferrer">API key</a>{' '}
                com acesso a <code>Text to Speech</code> e <code>User</code>.
            </>
        ),
        placeholder: 'sk_...',
    },
    azure: {
        body: (
            <>
                Voz do assistente pela Azure (Speech). Use a chave e a região do recurso de{' '}
                <a href="https://portal.azure.com/#create/Microsoft.CognitiveServicesSpeechServices" target="_blank" rel="noreferrer">Speech</a>.
                Depois escolha a voz em Configurações.
            </>
        ),
        placeholder: 'chave do recurso',
    },
};

function ConnectDialog({ driver, onClose }) {
    const hint = DRIVER_HINTS[driver.driver] ?? DRIVER_HINTS.clickup;
    const { data, setData, post, processing, errors, reset } = useForm({
        driver: driver.driver,
        name: driver.label,
        token: '',
        region: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('integrations.store'), {
            onSuccess: () => {
                reset('token');
                onClose();
            },
        });
    };

    return (
        <Dialog title={`Conectar ${driver.label}`} onClose={onClose}>
            <p className="dialog-body">{hint.body}</p>
            <form onSubmit={submit} style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                <div className="field">
                    <label>Nome (só pra você identificar)</label>
                    <input className="input" value={data.name} onChange={(e) => setData('name', e.target.value)} />
                </div>
                <div className="field">
                    <label>Token pessoal</label>
                    <input
                        className="input" type="password" autoFocus placeholder={hint.placeholder}
                        value={data.token} onChange={(e) => setData('token', e.target.value)}
                    />
                    {errors.token && <p className="form-error">{errors.token}</p>}
                </div>
                {driver.driver === 'azure' && (
                    <div className="field">
                        <label>Região</label>
                        <input className="input mono" placeholder="brazilsouth" value={data.region} onChange={(e) => setData('region', e.target.value.trim().toLowerCase())} />
                        {errors.region && <p className="form-error">{errors.region}</p>}
                    </div>
                )}
                <div className="dialog-actions">
                    <button type="button" className="btn btn-secondary" onClick={onClose}>Cancelar</button>
                    <button type="submit" className="btn btn-primary" disabled={processing || !data.token.trim() || (driver.driver === 'azure' && !data.region)}>
                        {processing ? <Spinner /> : 'Conectar'}
                    </button>
                </div>
            </form>
        </Dialog>
    );
}

// warning: texto de confirmação (conta em uso); sem ele desconecta direto.
function DisconnectButton({ integrationId, warning = null }) {
    const [disconnecting, setDisconnecting] = useState(false);
    const [confirming, setConfirming] = useState(false);

    const disconnect = () => {
        setDisconnecting(true);
        router.delete(route('integrations.destroy', integrationId), {
            preserveScroll: true,
            onFinish: () => {
                setDisconnecting(false);
                setConfirming(false);
            },
        });
    };

    return (
        <>
            <button type="button" className="btn btn-secondary btn-sm" onClick={() => (warning ? setConfirming(true) : disconnect())} disabled={disconnecting}>
                {disconnecting ? <Spinner /> : 'Desconectar'}
            </button>
            {confirming && (
                <Dialog title="Desconectar conta?" onClose={() => setConfirming(false)}>
                    <p className="dialog-body">{warning}</p>
                    <div className="dialog-actions">
                        <button type="button" className="btn btn-secondary" onClick={() => setConfirming(false)} disabled={disconnecting}>Cancelar</button>
                        <button type="button" className="btn btn-primary" onClick={disconnect} disabled={disconnecting}>
                            {disconnecting ? <Spinner /> : 'Desconectar'}
                        </button>
                    </div>
                </Dialog>
            )}
        </>
    );
}

function MakeDefaultButton({ integrationId }) {
    const [saving, setSaving] = useState(false);

    return (
        <button
            type="button" className="btn btn-secondary btn-sm" disabled={saving}
            onClick={() => {
                setSaving(true);
                router.post(route('integrations.default', integrationId), {}, { preserveScroll: true, onFinish: () => setSaving(false) });
            }}
        >
            {saving ? <Spinner /> : 'Tornar padrão'}
        </button>
    );
}

// Quem perde a conta ao desconectar: espaços fixados nela e, se for a
// padrão, todos os sem conta fixa (passam pra próxima).
function disconnectWarning(account, accounts) {
    const parts = [];
    if (account.projects_count > 0) {
        parts.push(`${account.projects_count} ${account.projects_count === 1 ? 'espaço usa' : 'espaços usam'} esta conta e ${account.projects_count === 1 ? 'volta' : 'voltam'} para a padrão.`);
    }
    if (account.is_default && accounts.length > 1) {
        parts.push('Ela é a padrão: os espaços sem conta escolhida e o editor passam para outra conta.');
    }
    if (parts.length === 0) return null;

    return `${parts.join(' ')} Terminais abertos mantêm a conta antiga até reiniciar.`;
}

function DriverItem({ driver, githubAccounts, onConnect }) {
    const hint = DRIVER_HINTS[driver.driver] ?? DRIVER_HINTS.clickup;
    const isGitHub = driver.driver === 'github';

    const account = isGitHub
        ? githubAccounts.map((a) => `@${a.login}${a.is_default && githubAccounts.length > 1 ? ' (padrão)' : ''}`).join(' · ') || null
        : driver.connected
            ? `${driver.name}${driver.driver === 'azure' && driver.account ? ` · ${driver.account}` : ''}`
            : null;

    const actions = isGitHub ? (
        <button type="button" className={driver.connected ? 'btn btn-secondary btn-sm' : 'btn btn-primary btn-sm'} onClick={() => onConnect(driver)}>
            {driver.connected ? 'Adicionar conta' : 'Conectar'}
        </button>
    ) : driver.connected ? (
        <DisconnectButton integrationId={driver.integrationId} />
    ) : (
        <button type="button" className="btn btn-primary btn-sm" onClick={() => onConnect(driver)}>Conectar</button>
    );

    return (
        <AccordionItem value={driver.driver}>
            <AccordionTrigger actions={actions}>
                <span className="provider-logo">{driver.label.slice(0, 2)}</span>
                <span style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                    <span className="row">
                        {driver.label}
                        <span className={driver.connected ? 'tag tag-accent' : 'tag tag-neutral'}>
                            {driver.connected ? 'Conectado' : 'Não conectado'}
                        </span>
                    </span>
                    {account && <span className="muted truncate-1" style={{ fontSize: '12px', fontWeight: 400 }}>{account}</span>}
                </span>
            </AccordionTrigger>
            <AccordionContent>
                <p style={{ margin: 0, lineHeight: 1.6 }}>{hint.body}</p>
                {isGitHub && githubAccounts.length > 0 && (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '8px', marginTop: '12px' }}>
                        {githubAccounts.map((a) => (
                            <div key={a.id} className="row" style={{ justifyContent: 'space-between' }}>
                                <span>
                                    @{a.login} <span className="muted">· {a.name}</span>
                                    {a.is_default && githubAccounts.length > 1 && <span className="tag tag-neutral" style={{ marginLeft: '8px' }}>Padrão</span>}
                                    {a.projects_count > 0 && <span className="muted" style={{ marginLeft: '8px', fontSize: '12px' }}>{a.projects_count} {a.projects_count === 1 ? 'espaço' : 'espaços'}</span>}
                                </span>
                                <span className="row" style={{ gap: '6px' }}>
                                    {!a.is_default && <MakeDefaultButton integrationId={a.id} />}
                                    <DisconnectButton integrationId={a.id} warning={disconnectWarning(a, githubAccounts)} />
                                </span>
                            </div>
                        ))}
                    </div>
                )}
            </AccordionContent>
        </AccordionItem>
    );
}

export default function Integrations({ drivers, githubAccounts = [] }) {
    const [connecting, setConnecting] = useState(null);

    return (
        <AuthenticatedLayout>
            <Head title="Integrações" />

            <div className="page page-narrow">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Integrações</h1>
                        <p className="page-subtitle">
                            Conecte um quadro de tarefas (depois, dentro de cada espaço, escolha qual lista alimenta ele) ou o GitHub pro editor criar PRs.
                        </p>
                    </div>
                </header>

                <h6 className="section-label">
                    Provedores <span className="count">{drivers.filter((d) => d.connected).length}/{drivers.length} conectados</span>
                </h6>
                <Accordion type="multiple" variant="bordered" defaultValue={drivers.filter((d) => !d.connected).map((d) => d.driver)}>
                    {drivers.map((driver) => (
                        <DriverItem key={driver.driver} driver={driver} githubAccounts={githubAccounts} onConnect={setConnecting} />
                    ))}
                </Accordion>
            </div>

            {connecting && <ConnectDialog driver={connecting} onClose={() => setConnecting(null)} />}
        </AuthenticatedLayout>
    );
}
