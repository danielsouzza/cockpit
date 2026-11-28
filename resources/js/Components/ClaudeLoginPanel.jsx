import Terminal from '@/Components/Terminal';
import { getJson, xsrfHeader } from '@/lib/http';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Primeiro acesso sem credencial do Claude: abre um `claude` numa pasta
 * neutra pra fazer o login uma vez (vale pra todos os projetos).
 */
export default function ClaudeLoginPanel({ wsUrl }) {
    const [state, setState] = useState('starting'); // starting | open | closed | done | error

    const open = () => {
        setState('starting');
        getJson(route('claude.login'), { method: 'POST', headers: xsrfHeader() })
            .then(() => setState('open'))
            .catch(() => setState('error'));
    };

    useEffect(open, []);

    const onExit = () => {
        getJson(route('claude.login.status'))
            .then(({ logged_in }) => setState(logged_in ? 'done' : 'closed'))
            .catch(() => setState('closed'));
    };

    useEffect(() => {
        if (state !== 'open') return undefined;
        const timer = setInterval(() => {
            getJson(route('claude.login.status'))
                .then(({ logged_in }) => logged_in && setState('done'))
                .catch(() => {});
        }, 3000);
        return () => clearInterval(timer);
    }, [state]);

    const close = () => {
        getJson(route('claude.login.stop'), { method: 'DELETE', headers: xsrfHeader() })
            .catch(() => {})
            .finally(() => router.reload({ only: ['claudeLogin'] }));
    };

    return (
        <section style={{ marginBottom: '24px' }}>
            <h6 className="section-label">Entrar no Claude Code</h6>
            <div className="panel">
                {state === 'error' && <div className="panel-body muted">Agent-runner indisponível.</div>}
                {state === 'done' && (
                    <div className="panel-body row" style={{ justifyContent: 'space-between' }}>
                        <span>Login feito.</span>
                        <button type="button" className="btn btn-primary" onClick={close}>Fechar</button>
                    </div>
                )}
                {state === 'closed' && (
                    <div className="panel-body row" style={{ justifyContent: 'space-between' }}>
                        <span className="muted">Terminal fechado.</span>
                        <button type="button" className="btn btn-primary" onClick={open}>Abrir de novo</button>
                    </div>
                )}
                {state === 'open' && (
                    <div style={{ height: '420px', overflow: 'hidden' }}>
                        <Terminal wsUrl={wsUrl} onExit={onExit} onNotRunning={onExit} />
                    </div>
                )}
            </div>
        </section>
    );
}
