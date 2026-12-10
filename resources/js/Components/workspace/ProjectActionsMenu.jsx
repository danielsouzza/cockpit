import Spinner from '@/Components/Spinner';
import Dialog from '@/Components/ui/Dialog';
import { getJson } from '@/lib/http';
import { Link, router } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useEffect, useState } from 'react';

const Icon = {
    dots: <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.8" /><circle cx="12" cy="12" r="1.8" /><circle cx="19" cy="12" r="1.8" /></svg>,
    pencil: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>,
    trash: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 6h18" /><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6" /><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" /></svg>,
    pr: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="18" cy="18" r="3" /><circle cx="6" cy="6" r="3" /><path d="M13 6h3a2 2 0 0 1 2 2v7" /><line x1="6" y1="9" x2="6" y2="21" /></svg>,
    stop: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><circle cx="12" cy="12" r="9" /><path d="M9 9h6v6H9z" /></svg>,
    doc: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8Z" /><path d="M14 3v5h5" /><path d="M9 13h6M9 17h4" /></svg>,
};

function MenuItem({ icon, label, danger, onClick }) {
    return (
        <button type="button" className={`menu-item menu-item-row${danger ? ' menu-item-danger' : ''}`} onClick={onClick}>
            <span className="menu-item-icon">{icon}</span>
            <span style={{ flex: 1 }}>{label}</span>
        </button>
    );
}

// Só o nome de exibição — pasta, subdomínio, containers e git não mudam.
// Exportado: a lista de espaços (Dashboard) renomeia sem abrir o espaço.
function RenameDialog({ project, onClose }) {
    const [name, setName] = useState(project.name);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);

    const save = (e) => {
        e.preventDefault();
        if (!name.trim() || name.trim() === project.name) return onClose();
        setBusy(true);
        router.patch(route('projects.update', project.id), { name: name.trim() }, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: (errors) => setError(errors.name),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Dialog title="Renomear espaço" onClose={onClose}>
            <form onSubmit={save} className="stack">
                <div className="field">
                    <label>Nome</label>
                    <input className="input" autoFocus maxLength={60} value={name} onChange={(e) => setName(e.target.value)} onFocus={(e) => e.target.select()} />
                    {error && <p className="form-error">{error}</p>}
                    <p className="form-hint mono" style={{ margin: 0 }}>{[project.path, project.preview_host ?? `${project.slug}.localhost`].filter(Boolean).join(' · ')}</p>
                </div>
                <div className="dialog-actions">
                    <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>Cancelar</button>
                    <button type="submit" className="btn btn-primary" disabled={busy || !name.trim()}>{busy ? <Spinner /> : 'Salvar'}</button>
                </div>
            </form>
        </Dialog>
    );
}

// Só tira do Cockpit (linha no banco + hooks) — pasta, containers e git ficam.
function RemoveDialog({ project, onClose }) {
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);

    const remove = () => {
        setBusy(true);
        router.delete(route('projects.destroy', project.id), {
            onSuccess: onClose,
            onError: (errors) => setError(errors.project),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Dialog title={`Excluir ${project.name} do Cockpit?`} onClose={busy ? undefined : onClose}>
            <p className="dialog-body">O projeto sai da lista do Cockpit. Os arquivos locais, o repositório Git e os containers ficam preservados.</p>
            {error && <p className="form-error">{error}</p>}
            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>Cancelar</button>
                <button type="button" className="btn btn-danger" onClick={remove} disabled={busy}>{busy ? <Spinner /> : 'Excluir do Cockpit'}</button>
            </div>
        </Dialog>
    );
}

// Frente (worktree): remove worktree + container. Com mudanças não
// commitadas o backend recusa e oferece "mesmo assim".
function EndInstanceDialog({ project, onClose }) {
    const [error, setError] = useState(null);
    const [needsConfirm, setNeedsConfirm] = useState(false);
    const [busy, setBusy] = useState(false);

    const attempt = (confirmed) => {
        setBusy(true);
        router.delete(route('instances.destroy', project.id), {
            data: { confirmed },
            onError: (errors) => { setError(errors.instance); setNeedsConfirm(true); },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Dialog title="Encerrar frente?" onClose={onClose}>
            <p className="dialog-body">Remove o worktree e os containers. O nome da branch gerada para a frente fica livre. Commits ainda fora da main ficam em uma branch de arquivo.</p>
            {error && <p className="form-error">{error}</p>}
            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>Cancelar</button>
                <button type="button" className="btn btn-danger" onClick={() => attempt(needsConfirm)} disabled={busy}>
                    {busy ? <Spinner /> : needsConfirm ? 'Encerrar mesmo assim' : 'Encerrar frente'}
                </button>
            </div>
        </Dialog>
    );
}

const SCOPE_LABEL = { global: 'Global', parent: 'Pasta acima', project: 'Projeto' };

// O que o agente deste espaço lê ao começar (CLAUDE.md global + das
// pastas até a do projeto) e as skills que ele enxerga. Só leitura.
function InstructionsDialog({ project, onClose }) {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);

    useEffect(() => {
        getJson(route('projects.instructions', project.id)).then(setData).catch((e) => setError(e.message));
    }, [project.id]);

    return (
        <Dialog title="Instruções do agente" onClose={onClose}>
            <p className="dialog-body">O Claude deste espaço lê estes arquivos ao começar, nesta ordem.</p>
            {error && <p className="form-error">{error}</p>}
            {!data && !error && <Spinner />}
            {data && (
                <div className="stack instructions-list">
                    {data.global_error && <p className="form-error" style={{ margin: 0 }}>Global: {data.global_error}</p>}
                    {data.files.length === 0 && <p className="muted" style={{ margin: 0 }}>Nenhum CLAUDE.md.</p>}
                    {data.files.map((f) => (
                        <details key={f.path} className="instructions-file">
                            <summary>
                                <span className="tag tag-neutral">{SCOPE_LABEL[f.scope] ?? f.scope}</span>
                                <span className="mono truncate-1">{f.path}</span>
                            </summary>
                            <pre className="instructions-content">{f.content || '(vazio)'}</pre>
                        </details>
                    ))}
                    {(data.skills.project.length > 0 || data.skills.global.length > 0) && (
                        <p className="muted" style={{ margin: 0, fontSize: '12.5px' }}>
                            Skills: {[...data.skills.project, ...data.skills.global].map((s) => <code key={s} style={{ marginRight: '6px' }}>/{s}</code>)}
                        </p>
                    )}
                    <p className="form-hint" style={{ margin: 0 }}>Global: edite em Configurações · do projeto: abra no editor.</p>
                </div>
            )}
            <div className="dialog-actions">
                <Link href={route('settings.index')} className="btn btn-secondary">Configurações</Link>
                <button type="button" className="btn btn-primary" onClick={onClose}>Fechar</button>
            </div>
        </Dialog>
    );
}

/**
 * "⋯" da barra do espaço — ações de vez em quando (renomear,
 * remover/encerrar) num menu, em vez de botões soltos na barra.
 */
export default function ProjectActionsMenu({ project, onPullRequest }) {
    const [open, setOpen] = useState(false);
    const [dialog, setDialog] = useState(null); // rename | remove | end

    const run = (fn) => () => { setOpen(false); fn(); };

    return (
        <>
            <Popover.Root open={open} onOpenChange={setOpen}>
                <Popover.Trigger asChild>
                    <button type="button" className="topbar-icon-btn" title={`Mais ações de ${project.name}`} aria-label={`Mais ações de ${project.name}`}>
                        {Icon.dots}
                    </button>
                </Popover.Trigger>
                <Popover.Portal>
                    <Popover.Content side="bottom" align="end" sideOffset={6} collisionPadding={12} className="flyout menu">
                        <div className="menu-head">
                            <div className="menu-head-text">
                                <span className="menu-head-name">{project.name}</span>
                                <span className="menu-head-sub mono">{project.preview_host ?? `${project.slug}.localhost`}</span>
                            </div>
                        </div>
                        {onPullRequest && <MenuItem icon={Icon.pr} label="Gerar PR…" onClick={run(onPullRequest)} />}
                        {!project.is_worktree && <MenuItem icon={Icon.pencil} label="Renomear…" onClick={run(() => setDialog('rename'))} />}
                        <MenuItem icon={Icon.doc} label="Instruções do agente…" onClick={run(() => setDialog('instructions'))} />
                        <div className="menu-sep" />
                        {project.is_worktree
                            ? <MenuItem icon={Icon.stop} label="Encerrar frente…" danger onClick={run(() => setDialog('end'))} />
                            : <MenuItem icon={Icon.trash} label="Excluir do Cockpit…" danger onClick={run(() => setDialog('remove'))} />}
                    </Popover.Content>
                </Popover.Portal>
            </Popover.Root>

            {dialog === 'rename' && <RenameDialog project={project} onClose={() => setDialog(null)} />}
            {dialog === 'remove' && <RemoveDialog project={project} onClose={() => setDialog(null)} />}
            {dialog === 'end' && <EndInstanceDialog project={project} onClose={() => setDialog(null)} />}
            {dialog === 'instructions' && <InstructionsDialog project={project} onClose={() => setDialog(null)} />}
        </>
    );
}
