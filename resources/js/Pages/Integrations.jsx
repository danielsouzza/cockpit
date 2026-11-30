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
            </>
        ),
        placeholder: 'ghp_...',
    },
    elevenlabs: {
        body: (
            <>
                Voz do assistente (Jarvis). Opcional: sem ela, ele fala com a voz do navegador. Crie uma{' '}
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

function DriverItem({ driver, onConnect }) {
    const [disconnecting, setDisconnecting] = useState(false);
    const hint = DRIVER_HINTS[driver.driver] ?? DRIVER_HINTS.clickup;

    const disconnect = () => {
        setDisconnecting(true);
        router.delete(route('integrations.destroy', driver.integrationId), {
            preserveScroll: true,
            onFinish: () => setDisconnecting(false),
        });
    };

    const account = driver.connected
        ? `${driver.name}${driver.driver === 'github' && driver.account ? ` · @${driver.account}` : ''}${driver.driver === 'azure' && driver.account ? ` · ${driver.account}` : ''}`
        : null;

    return (
        <AccordionItem value={driver.driver}>
            <AccordionTrigger
                actions={driver.connected ? (
                    <button type="button" className="btn btn-secondary btn-sm" onClick={disconnect} disabled={disconnecting}>
                        {disconnecting ? <Spinner /> : 'Desconectar'}
                    </button>
                ) : (
                    <button type="button" className="btn btn-primary btn-sm" onClick={() => onConnect(driver)}>Conectar</button>
                )}
            >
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
            </AccordionContent>
        </AccordionItem>
    );
}

export default function Integrations({ drivers }) {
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
                        <DriverItem key={driver.driver} driver={driver} onConnect={setConnecting} />
                    ))}
                </Accordion>
            </div>

            {connecting && <ConnectDialog driver={connecting} onClose={() => setConnecting(null)} />}
        </AuthenticatedLayout>
    );
}
