import Spinner from '@/Components/Spinner';
import AgentView from '@/Components/AgentView';
import ChatView from '@/Components/chat/ChatView';
import AgentPicker from '@/Components/chat/AgentPicker';
import { projectAgent, rememberProjectAgent } from '@/Components/chat/projectAgent';
import TransferContext from '@/Components/chat/TransferContext';
import AndroidPreview from '@/Components/preview/AndroidPreview';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import Dialog from '@/Components/ui/Dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import BranchPicker from '@/Components/workspace/BranchPicker';
import { branchOptions, localName as toLocal } from '@/Components/workspace/branches';
import ContainerLogs from '@/Components/workspace/ContainerLogs';
import EnvironmentPanel from '@/Components/workspace/EnvironmentPanel';
import FrontPicker from '@/Components/workspace/FrontPicker';
import RepoPicker from '@/Components/workspace/RepoPicker';
import AccountPicker, { GitHubIcon } from '@/Components/workspace/AccountPicker';
import ProjectActionsMenu from '@/Components/workspace/ProjectActionsMenu';
import useProjectDocker, { projectDockerStatus } from '@/Components/workspace/useProjectDocker';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { getJson, xsrfHeader } from '@/lib/http';
import { useEffect, useMemo, useRef, useState } from 'react';

function NewInstanceDialog({ project, baseBranches, open, onClose }) {
    const checkedOut = baseBranches?.checkedOut ?? [];
    const local = baseBranches?.local ?? [];
    // '' = HEAD atual do projeto (detached, ou git não listou nada).
    const { data, setData, post, processing, errors, reset } = useForm({ name: '', base: baseBranches?.current ?? '', existing: false });

    // Modo "branch existente": remota só aparece se ainda não tem a local
    // correspondente (senão é a mesma branch duas vezes), e git não deixa
    // a mesma branch em dois worktrees — as já em uso ficam desabilitadas.
    const localName = (b) => toLocal(baseBranches, b);
    const branches = data.existing ? branchOptions(baseBranches) : (baseBranches?.all ?? []);
    const inUse = (b) => data.existing && checkedOut.includes(localName(b));

    const toggleExisting = (existing) => {
        const all = baseBranches?.all ?? [];
        setData((current) => ({
            ...current,
            existing,
            base: existing
                ? (all.find((b) => local.includes(b) && !checkedOut.includes(b)) ?? '')
                : (baseBranches?.current ?? ''),
        }));
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('instances.store', project.id), {
            onSuccess: () => {
                reset();
                onClose();
            },
        });
    };

    if (!open) return null;

    const slug = data.name.trim().toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '') || '…';

    return (
        <Dialog title="Nova frente de trabalho" onClose={onClose}>
            <p className="dialog-body">Git worktree com container e subdomínio próprios.</p>
            <form onSubmit={submit} className="stack">
                <label className="check">
                    <input type="checkbox" checked={data.existing} onChange={(e) => toggleExisting(e.target.checked)} />
                    Usar branch existente (não criar uma nova)
                </label>
                <div className="field">
                    <label>Nome da frente{data.existing && ' (opcional)'}</label>
                    <input
                        className="input"
                        autoFocus
                        placeholder={data.existing ? 'padrão: nome da branch' : 'ex: checkout-v2'}
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                    />
                    {errors.name && <p className="form-error">{errors.name}</p>}
                </div>
                <div className="field">
                    <label>{data.existing ? 'Branch' : 'Branch base'}</label>
                    <select className="input" value={data.base} onChange={(e) => setData('base', e.target.value)}>
                        {!data.existing && !baseBranches?.current && <option value="">HEAD atual do espaço</option>}
                        {data.existing && !data.base && <option value="" disabled>nenhuma branch livre</option>}
                        {branches.map((b) => (
                            <option key={b} value={b} disabled={inUse(b)}>
                                {inUse(b) ? `${b} (em uso)` : b === baseBranches?.current ? `${b} (atual)` : b}
                            </option>
                        ))}
                    </select>
                    {errors.base && <p className="form-error">{errors.base}</p>}
                </div>
                <p className="form-hint mono" style={{ margin: 0 }}>
                    {data.existing
                        ? `branch: ${data.base ? localName(data.base) : '…'} (existente)`
                        : `branch: feature/${slug} ← ${data.base || 'HEAD'}`}
                </p>
                {processing && (
                    <div className="callout callout-accent" style={{ fontSize: '12.5px', alignItems: 'center' }}>
                        <Spinner />
                        <span className="callout-body">Enfileirando a criação da frente…</span>
                    </div>
                )}
                <div className="dialog-actions">
                    <button type="button" className="btn btn-secondary" onClick={onClose} disabled={processing}>Cancelar</button>
                    <button type="submit" className="btn btn-primary" disabled={processing || (data.existing ? !data.base : !data.name.trim())}>
                        {processing ? <Spinner /> : 'Criar frente'}
                    </button>
                </div>
            </form>
        </Dialog>
    );
}

function NewBoardForm({ project, integrations, onDone }) {
    const { data, setData, post, processing, errors } = useForm({
        integration_id: integrations[0]?.id ?? '',
        external_list_id: '',
        name: '',
    });
    const [lists, setLists] = useState([]);
    const [loadingLists, setLoadingLists] = useState(false);
    const [loadError, setLoadError] = useState(null);

    useEffect(() => {
        if (!data.integration_id) return;

        setLoadingLists(true);
        setLoadError(null);
        getJson(route('integrations.lists', data.integration_id))
            .then((body) => {
                setLists(body.lists);
                if (body.lists[0]) {
                    setData((current) => ({ ...current, external_list_id: body.lists[0].id, name: body.lists[0].path }));
                }
            })
            .catch((e) => setLoadError(e.message || 'Falha buscando listas do ClickUp.'))
            .finally(() => setLoadingLists(false));
    }, [data.integration_id]);

    if (integrations.length === 0) {
        return (
            <div className="empty" style={{ padding: '24px' }}>
                <span>Nenhuma integração conectada ainda.</span>
                <a href={route('integrations.index')} className="btn btn-primary">Conectar uma</a>
            </div>
        );
    }

    const submit = (e) => {
        e.preventDefault();
        post(route('work-boards.store', project.id), { onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="panel panel-body stack" style={{ maxWidth: '520px' }}>
            <h6 className="section-label" style={{ margin: 0 }}>Vincular lista</h6>
            <div className="field">
                <label>Integração</label>
                <select className="input" value={data.integration_id} onChange={(e) => setData('integration_id', e.target.value)}>
                    {integrations.map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
                </select>
            </div>
            <div className="field">
                <label>Lista</label>
                {loadingLists ? (
                    <div className="row muted" style={{ fontSize: '13px', minHeight: '36px' }}><Spinner /> buscando listas…</div>
                ) : loadError ? (
                    <p className="form-error" style={{ margin: 0 }}>{loadError}</p>
                ) : (
                    <select
                        className="input"
                        value={data.external_list_id}
                        onChange={(e) => {
                            const list = lists.find((l) => l.id === e.target.value);
                            setData((current) => ({ ...current, external_list_id: e.target.value, name: list?.path ?? current.name }));
                        }}
                    >
                        {lists.map((l) => <option key={l.id} value={l.id}>{l.path}</option>)}
                    </select>
                )}
                {errors.external_list_id && <p className="form-error">{errors.external_list_id}</p>}
            </div>
            <button type="submit" className="btn btn-primary" style={{ alignSelf: 'flex-end' }} disabled={processing || !data.external_list_id.trim()}>
                {processing ? <Spinner /> : 'Vincular lista'}
            </button>
        </form>
    );
}

/**
 * Uma coluna por status distinto entre os itens — ordem é a de
 * primeira aparição na lista sincronizada (que já vem na ordem do
 * ClickUp), não alfabética. Sem status vira sua própria coluna
 * "Sem status" no fim, não some.
 */
function groupByStatus(items) {
    const order = [];
    const byStatus = new Map();

    for (const item of items) {
        const status = item.externalStatus ?? 'Sem status';
        if (!byStatus.has(status)) {
            byStatus.set(status, []);
            order.push(status);
        }
        byStatus.get(status).push(item);
    }

    return order.map((status) => [status, byStatus.get(status)]);
}

function WorkItemCard({ item, onView, onStart, starting }) {
    return (
        <div className="work-card">
            <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: '8px' }}>
                <p style={{ margin: 0, fontSize: '13.5px', fontWeight: 500 }}>{item.title}</p>
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-icon" title="Ver detalhes" onClick={onView} style={{ flex: 'none', width: '28px', height: '28px' }}>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6">
                        <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                </button>
            </div>
            {item.description && (
                <p
                    className="text-muted"
                    style={{
                        margin: 0, fontSize: '12.5px', whiteSpace: 'pre-line',
                        display: '-webkit-box', WebkitLineClamp: 3, WebkitBoxOrient: 'vertical', overflow: 'hidden',
                    }}
                >
                    {item.description}
                </p>
            )}
            <button
                type="button"
                className={item.started ? 'btn btn-secondary btn-sm' : 'btn btn-primary btn-sm'}
                style={{ alignSelf: 'flex-start' }}
                onClick={onStart}
                disabled={starting}
            >
                {starting ? <Spinner /> : item.started ? 'Reiniciar' : 'Iniciar'}
            </button>
        </div>
    );
}

function TaskDetailDialog({ item, onClose }) {
    if (!item) return null;

    return (
        <Dialog onClose={onClose} style={{ maxHeight: '80vh', overflow: 'auto' }}>
            <span className="tag tag-neutral" style={{ alignSelf: 'flex-start' }}>{item.externalStatus ?? 'sem coluna'}</span>
            <h3 className="dialog-title">{item.title}</h3>
            <p className="dialog-body" style={{ whiteSpace: 'pre-line' }}>
                {item.description || 'Sem descrição.'}
            </p>
            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose}>Fechar</button>
            </div>
        </Dialog>
    );
}

function TasksPanel({ project, integrations, workBoards: initialWorkBoards, onItemStarted }) {
    const [workBoards, setWorkBoards] = useState(initialWorkBoards);
    const [addingBoard, setAddingBoard] = useState(false);
    const [startingId, setStartingId] = useState(null);
    const [syncingBoardId, setSyncingBoardId] = useState(null);
    const [viewingItem, setViewingItem] = useState(null);
    const [onlyMine, setOnlyMine] = useState(false);

    function refresh() {
        router.reload({
            only: ['workBoards'],
            onSuccess: (page) => setWorkBoards(page.props.workBoards),
        });
    }

    function startItem(item) {
        setStartingId(item.id);
        router.post(route('work-items.start', item.id), {}, {
            // Sem isso, o clique parecia não fazer nada — o prompt ia
            // pro terminal do claude de verdade, mas você continuava
            // olhando pra aba Tarefas sem ver acontecer.
            onSuccess: onItemStarted,
            onFinish: () => setStartingId(null),
        });
    }

    function syncBoard(board) {
        setSyncingBoardId(board.id);
        router.post(route('work-boards.sync', board.id), {}, {
            preserveScroll: true,
            onSuccess: refresh,
            onFinish: () => setSyncingBoardId(null),
        });
    }

    function removeBoard(board) {
        router.delete(route('work-boards.destroy', board.id), {
            preserveScroll: true,
            onSuccess: refresh,
        });
    }

    const mineCount = workBoards.reduce(
        (total, board) => total + board.workItems.filter((item) => item.assigneeIds?.includes(board.myUserId)).length,
        0,
    );

    // Controlado por "fechados" (não "abertos"): quadro recém-vinculado já entra aberto.
    const [closedBoards, setClosedBoards] = useState([]);
    const boardIds = workBoards.map((board) => String(board.id));

    return (
        <div style={{ flex: 1, overflow: 'auto', display: 'flex', flexDirection: 'column', gap: '14px' }}>
            {workBoards.length > 0 && (
                <div className="row">
                    <button type="button" className="chip" data-active={onlyMine} onClick={() => setOnlyMine((current) => !current)}>
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                            <circle cx="12" cy="8" r="4"></circle>
                            <path d="M4 20c0-4 4-6 8-6s8 2 8 6"></path>
                        </svg>
                        Só as minhas
                        <span className="chip-count">{mineCount}</span>
                    </button>
                </div>
            )}

            {workBoards.length > 0 && (
                <Accordion
                    type="multiple"
                    variant="bordered"
                    value={boardIds.filter((id) => !closedBoards.includes(id))}
                    onValueChange={(open) => setClosedBoards(boardIds.filter((id) => !open.includes(id)))}
                >
                    {workBoards.map((board) => {
                        const visibleItems = onlyMine
                            ? board.workItems.filter((item) => item.assigneeIds?.includes(board.myUserId))
                            : board.workItems;
                        const columns = groupByStatus(visibleItems);

                        return (
                            <AccordionItem key={board.id} value={String(board.id)}>
                                <AccordionTrigger
                                    actions={
                                        <>
                                            <button type="button" className="btn btn-ghost btn-xs" onClick={() => syncBoard(board)} disabled={syncingBoardId === board.id}>
                                                {syncingBoardId === board.id ? <Spinner size={11} /> : 'Sincronizar'}
                                            </button>
                                            <button type="button" className="btn btn-ghost btn-ghost-danger btn-xs" onClick={() => removeBoard(board)}>
                                                Desvincular
                                            </button>
                                        </>
                                    }
                                >
                                    <span className="truncate-1">{board.name || `Lista ${board.externalListId}`}</span>
                                    <span className="chip-count">{visibleItems.length}</span>
                                </AccordionTrigger>
                                <AccordionContent>
                                    {board.workItems.length === 0 ? (
                                        <p className="muted" style={{ fontSize: '12px', margin: 0 }}>Nada sincronizado ainda.</p>
                                    ) : visibleItems.length === 0 ? (
                                        <p className="muted" style={{ fontSize: '12px', margin: 0 }}>Nenhuma tarefa sua nessa lista.</p>
                                    ) : (
                                        <div className="kanban">
                                            {columns.map(([status, items]) => (
                                                <div key={status} className="kanban-col">
                                                    <div className="kanban-col-head">
                                                        <span className="tag tag-neutral">{status}</span>
                                                        <span className="muted" style={{ fontSize: '11px' }}>{items.length}</span>
                                                    </div>
                                                    <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
                                                        {items.map((item) => (
                                                            <WorkItemCard
                                                                key={item.id}
                                                                item={item}
                                                                onView={() => setViewingItem(item)}
                                                                onStart={() => startItem(item)}
                                                                starting={startingId === item.id}
                                                            />
                                                        ))}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </AccordionContent>
                            </AccordionItem>
                        );
                    })}
                </Accordion>
            )}

            {addingBoard ? (
                <NewBoardForm project={project} integrations={integrations} onDone={() => { setAddingBoard(false); refresh(); }} />
            ) : (
                <button type="button" className="btn btn-ghost" style={{ alignSelf: 'flex-start' }} onClick={() => setAddingBoard(true)}>
                    + Vincular lista
                </button>
            )}

            <TaskDetailDialog item={viewingItem} onClose={() => setViewingItem(null)} />
        </div>
    );
}

function suggestedBody(commits) {
    return commits.length > 1 ? commits.map((c) => `- ${c}`).join('\n') : '';
}

function suggestedTitle(commits, branch) {
    if (commits.length === 1) return commits[0];
    const name = (branch ?? '').split('/').pop().replace(/[-_]+/g, ' ').trim();
    return name ? name.charAt(0).toUpperCase() + name.slice(1) : '';
}

// "Gerar PR": push da branch atual + PR no GitHub + reviewers, tudo daqui
// — sem abrir o editor. Token vem de Integrações → GitHub.
/**
 * "Gerar PR" no espaço monorepo: antes do diálogo de sempre, escolher de
 * qual repositório de dentro (pula a escolha se só houver um).
 */
function PullRequestEntry({ project, repos, repo: initialRepo, onClose }) {
    const only = repos.length === 1 ? repos[0].name : null;
    const [repo, setRepo] = useState(initialRepo ?? only);

    if (!project.monorepo || repo) return <PullRequestDialog project={project} repo={project.monorepo ? repo : null} onClose={onClose} />;

    return (
        <Dialog title="Gerar PR de qual repositório?" onClose={onClose} style={{ width: '440px', maxWidth: 'calc(100vw - 32px)' }}>
            {repos.length === 0 && <p className="dialog-body">Nenhuma subpasta com .git neste espaço.</p>}
            <div className="repo-choose">
                {repos.map((r) => (
                    <button key={r.name} type="button" className="repo-choose-item" onClick={() => setRepo(r.name)}>
                        <span className="repo-item-name">{r.name}</span>
                        <span className="front-item-branch">{r.branch ?? 'sem branch'}{r.changes > 0 ? ` · ${r.changes} ${r.changes === 1 ? 'alteração' : 'alterações'}` : ''}</span>
                    </button>
                ))}
            </div>
            <div className="dialog-actions"><button type="button" className="btn btn-secondary" onClick={onClose}>Cancelar</button></div>
        </Dialog>
    );
}

function PullRequestDialog({ project, repo = null, onClose }) {
    const [ctx, setCtx] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [form, setForm] = useState({ title: '', body: '', base: '', reviewers: [], draft: false });
    const [commits, setCommits] = useState([]);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);
    const [result, setResult] = useState(null);
    const [touched, setTouched] = useState({ title: false, body: false });

    useEffect(() => {
        getJson(route('projects.pull-request.show', repo ? { project: project.id, repo } : project.id))
            .then((json) => {
                setCtx(json);
                setCommits(json.commits);
                setForm((f) => ({ ...f, base: json.defaultBase, title: suggestedTitle(json.commits, json.branch), body: suggestedBody(json.commits) }));
            })
            .catch((e) => setLoadError(e.message));
    }, [project.id, repo]);

    // Trocou a base → commits "à frente" mudam; atualiza sugestão de
    // título/descrição só se você ainda não editou à mão.
    const changeBase = (base) => {
        setForm((f) => ({ ...f, base }));
        getJson(route('projects.pull-request.show', { project: project.id, base, ...(repo ? { repo } : {}) }))
            .then((json) => {
                if (!json.commits) return;
                setCommits(json.commits);
                setForm((f) => ({
                    ...f,
                    title: touched.title ? f.title : suggestedTitle(json.commits, ctx.branch),
                    body: touched.body ? f.body : suggestedBody(json.commits),
                }));
            })
            .catch(() => {});
    };

    const toggleReviewer = (login) => setForm((f) => ({
        ...f,
        reviewers: f.reviewers.includes(login) ? f.reviewers.filter((r) => r !== login) : [...f.reviewers, login],
    }));

    const submit = (e) => {
        e.preventDefault();
        setSending(true);
        setError(null);
        // fetch puro: a resposta é JSON com o link do PR, não navegação Inertia.
        getJson(route('projects.pull-request.store', project.id), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
            body: JSON.stringify(repo ? { ...form, repo } : form),
        })
            .then(setResult)
            .catch((e) => setError(e.message))
            .finally(() => setSending(false));
    };

    const errorStyle = { color: '#e08a8a', fontSize: '12px', margin: '4px 0 0', whiteSpace: 'pre-line' };

    return (
        <Dialog title={repo ? `Gerar PR · ${repo}` : 'Gerar PR'} onClose={sending ? undefined : onClose} style={{ width: '560px', maxWidth: 'calc(100vw - 32px)', maxHeight: '88vh', overflow: 'auto' }}>

            {!ctx && !loadError && <div style={{ padding: '18px 0', display: 'flex', justifyContent: 'center' }}><Spinner /></div>}

            {loadError && (
                <>
                    <p style={errorStyle}>{loadError}</p>
                    {loadError.includes('Integrações') && (
                        <p className="dialog-body"><a href={route('integrations.index')}>Abrir Integrações</a></p>
                    )}
                    <div className="dialog-actions"><button type="button" className="btn btn-secondary" onClick={onClose}>Fechar</button></div>
                </>
            )}

            {result && (
                <>
                    <p className="dialog-body">
                        PR #{result.number} criado:{' '}
                        <a href={result.url} target="_blank" rel="noreferrer">{result.url}</a>
                    </p>
                    {result.reviewersError && <p style={errorStyle}>{result.reviewersError}</p>}
                    <div className="dialog-actions">
                        <button type="button" className="btn btn-secondary" onClick={onClose}>Fechar</button>
                        <a className="btn btn-primary" href={result.url} target="_blank" rel="noreferrer">Abrir no GitHub</a>
                    </div>
                </>
            )}

            {ctx && !result && ctx.existing && (
                <>
                    <p className="dialog-body">
                        Já existe um PR aberto pra <code>{ctx.branch}</code>: #{ctx.existing.number} — {ctx.existing.title}.
                        Novos commits entram nele com um push.
                    </p>
                    <div className="dialog-actions">
                        <button type="button" className="btn btn-secondary" onClick={onClose}>Fechar</button>
                        <a className="btn btn-primary" href={ctx.existing.url} target="_blank" rel="noreferrer">Abrir PR</a>
                    </div>
                </>
            )}

            {ctx && !result && !ctx.existing && (
                <form onSubmit={submit} style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                    <p className="dialog-body" style={{ margin: 0 }}>
                        <code>{ctx.repository}</code> · <code>{ctx.branch}</code> → base. Faz push da branch antes de abrir
                        {ctx.account && <> (como <code>@{ctx.account}</code>)</>}.
                    </p>

                    {ctx.uncommitted > 0 && (
                        <div className="callout callout-warn" style={{ fontSize: '12.5px', padding: '8px 12px' }}>
                            {ctx.uncommitted} arquivo(s) com mudança não commitada — não entram no PR.
                        </div>
                    )}

                    <div className="field">
                        <label>Base</label>
                        <select className="input" value={form.base} onChange={(e) => changeBase(e.target.value)}>
                            {ctx.bases.map((b) => <option key={b} value={b}>{b}</option>)}
                        </select>
                        <p className="form-hint">
                            {commits.length === 0 ? 'Nenhum commit à frente dessa base.' : `${commits.length} commit(s) à frente.`}
                        </p>
                    </div>

                    <div className="field">
                        <label>Título</label>
                        <input
                            className="input" autoFocus value={form.title}
                            onChange={(e) => { setTouched((t) => ({ ...t, title: true })); setForm((f) => ({ ...f, title: e.target.value })); }}
                        />
                    </div>

                    <div className="field">
                        <label>Descrição</label>
                        <textarea
                            className="input" rows={8} value={form.body} placeholder="O que muda, como testar…"
                            onChange={(e) => { setTouched((t) => ({ ...t, body: true })); setForm((f) => ({ ...f, body: e.target.value })); }}
                        />
                    </div>

                    <div className="field">
                        <label>Reviewers</label>
                        {ctx.reviewers.length === 0 ? (
                            <p className="form-hint" style={{ margin: 0 }}>Nenhum colaborador disponível nesse repo.</p>
                        ) : (
                            <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px' }}>
                                {ctx.reviewers.map((login) => {
                                    const on = form.reviewers.includes(login);
                                    return (
                                        <button key={login} type="button" onClick={() => toggleReviewer(login)} className="chip" data-active={on}>
                                            {on ? '✓ ' : ''}@{login}
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    <label className="check" style={{ fontSize: '13px' }}>
                        <input type="checkbox" checked={form.draft} onChange={(e) => setForm((f) => ({ ...f, draft: e.target.checked }))} />
                        Abrir como draft
                    </label>

                    {error && <p style={errorStyle}>{error}</p>}

                    <div className="dialog-actions">
                        <button type="button" className="btn btn-secondary" onClick={onClose} disabled={sending}>Cancelar</button>
                        <button type="submit" className="btn btn-primary" disabled={sending || !form.title.trim() || !form.base}>
                            {sending ? <Spinner /> : 'Enviar PR'}
                        </button>
                    </div>
                </form>
            )}
        </Dialog>
    );
}

// Iniciar/parar os containers do projeto: um ícone, conforme o estado.
function DockerToggle({ running, checking, action, toggle }) {
    const busy = Boolean(checking || action);
    const title = action === 'start' ? 'Iniciando containers…'
        : action === 'stop' ? 'Parando containers…'
        : checking ? 'Consultando o Docker…'
        : running == null ? 'Estado do Docker indisponível'
        : running ? 'Parar containers' : 'Iniciar containers';

    return (
        <button type="button" className="topbar-icon-btn docker-toggle" data-running={running ? '' : undefined} onClick={toggle}
            disabled={busy || running == null} aria-busy={busy} title={title} aria-label={title}>
            {busy ? <Spinner /> : running ? (
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><rect x="5" y="5" width="14" height="14" rx="2.5" /></svg>
            ) : (
                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5Z" /></svg>
            )}
        </button>
    );
}

/**
 * Cada aba extra abre num subdomínio próprio (`s1.slug.localhost`) — o
 * navegador separa cookies por hostname, então cada aba é uma sessão
 * independente (logar como admin numa, cliente noutra, sem aba anônima).
 * O Traefik só roteia esses subdomínios depois do POST em
 * preview-sessions — ver PreviewRouteService. A aba "Padrão" é o host de
 * sempre, mesma sessão que você já tinha antes.
 */
// id + slug: o id sozinho é reaproveitado (projeto removido e outro
// criado, ou outra instalação no mesmo cockpit.localhost) e traria a
// URL/abas de um projeto antigo.
function previewSessionsKey(project) {
    return `cockpit.preview-sessions.${project.id}.${project.slug}`;
}

function loadPreviewSessions(project) {
    try {
        return JSON.parse(localStorage.getItem(previewSessionsKey(project))) ?? [];
    } catch {
        return [];
    }
}

function previewUrlsKey(project) {
    return `cockpit.preview-urls.${project.id}.${project.slug}`;
}

function loadPreviewUrls(project) {
    try {
        return JSON.parse(localStorage.getItem(previewUrlsKey(project))) ?? {};
    } catch {
        return {};
    }
}

/**
 * Liga o preview ao Claude do projeto: tools preview_* (MCP cockpit) →
 * agent-runner (/ws/preview) → aqui → iframe (public/preview-agent.js).
 * `navigate` é resolvido aqui (barra de endereço/histórico do Cockpit);
 * o resto vai pro agente dentro da página.
 */
function usePreviewAgentBridge({ project, wsBase, token, bridge, frames, navWaiters, agentReady, readyWaiters, agentResults }) {
    useEffect(() => {
        const onMessage = (e) => {
            const data = e.data;
            if (!data || typeof data.cockpitAgent !== 'string') return;
            if (data.cockpitAgent === 'ready') {
                agentReady.current.add(e.source);
                readyWaiters.current.splice(0).forEach((resolve) => resolve());
            }
            if (data.cockpitAgent === 'result' && agentResults.current.has(data.id)) {
                const { resolve, source } = agentResults.current.get(data.id);
                if (source !== e.source) return;
                agentResults.current.delete(data.id);
                resolve(data);
            }
        };
        window.addEventListener('message', onMessage);
        return () => window.removeEventListener('message', onMessage);
    }, []);

    useEffect(() => {
        if (!wsBase || !token || !project.path) return undefined;
        let ws;
        let retry;
        let closed = false;

        const wait = (ms, value) => new Promise((resolve) => setTimeout(() => resolve(value), ms));

        const frameFor = (tabId) => frames.current[tabId]?.contentWindow ?? null;

        const waitReady = async (tabId, ms) => {
            const started = Date.now();
            while (Date.now() - started < ms) {
                const win = frameFor(tabId);
                if (win && agentReady.current.has(win)) return win;
                await Promise.race([new Promise((resolve) => readyWaiters.current.push(resolve)), wait(300)]);
            }
            return null;
        };

        const run = async ({ action, args = {}, tab, timeout = 30000 }) => {
            const b = bridge.current;
            const target = tab ? b.tabs.find((t) => t.id === tab) : b.activeTab;
            if (!target) return { ok: false, error: `Aba "${tab}" não existe. Abas: ${b.tabs.map((t) => t.id).join(', ')}.` };
            if (target.id !== b.activeTab.id) b.setActive(target.id);

            if (action === 'navigate') {
                const url = String(args.url ?? '').trim();
                const navigated = new Promise((resolve) => (navWaiters.current[target.id] ??= []).push(resolve));
                if (url === 'back' || url === 'forward') {
                    if (!b.step(url === 'back' ? -1 : 1, target.id)) return { ok: false, error: `Não há para onde ${url === 'back' ? 'voltar' : 'avançar'}.` };
                } else if (url === 'reload') {
                    b.load(b.urls[target.id] ?? target.url, target.id);
                } else {
                    b.load(b.resolveUrl(url, target), target.id);
                }
                const reached = await Promise.race([navigated, wait(Math.min(timeout, 30000), null)]);
                if (!reached) return { ok: false, error: 'A página não terminou de carregar a tempo (ou o script do preview não está nela).' };
                await waitReady(target.id, 3000);
                return { ok: true, result: `abriu ${reached}`, url: reached };
            }

            const win = await waitReady(target.id, 5000);
            if (!win) {
                return { ok: false, error: 'O agente não está nesta página do preview (ainda carregando, página sem HTML, ou o Traefik precisa ser reiniciado pra injetar o script).' };
            }
            const id = crypto.randomUUID();
            const answer = new Promise((resolve) => agentResults.current.set(id, { resolve, source: win }));
            win.postMessage({ cockpitAgent: 'command', id, action, args }, '*');
            const data = await Promise.race([answer, wait(timeout, null)]);
            agentResults.current.delete(id);
            if (!data) return { ok: false, error: 'A página não respondeu (navegou no meio da ação?). Leia de novo com preview_snapshot.' };
            return { ok: data.ok, result: data.result, error: data.error, url: data.url };
        };

        const connect = () => {
            ws = new WebSocket(`${wsBase}/ws/preview?path=${encodeURIComponent(project.path)}&token=${encodeURIComponent(token)}`);
            ws.onmessage = async (event) => {
                let msg;
                try {
                    msg = JSON.parse(event.data);
                } catch {
                    return;
                }
                if (msg.type !== 'command') return;
                let reply;
                try {
                    reply = await run(msg);
                } catch (err) {
                    reply = { ok: false, error: err?.message ?? String(err) };
                }
                if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ type: 'result', id: msg.id, ...reply }));
            };
            ws.onclose = () => {
                if (!closed) retry = setTimeout(connect, 2000);
            };
        };

        // Várias abas do Cockpit no mesmo projeto: vale a que o usuário usou por último.
        const markActive = () => ws?.readyState === WebSocket.OPEN && ws.send(JSON.stringify({ type: 'active' }));
        window.addEventListener('focus', markActive);

        connect();

        return () => {
            closed = true;
            clearTimeout(retry);
            window.removeEventListener('focus', markActive);
            ws?.close();
        };
    }, [wsBase, token, project.path]);
}

const PREVIEW_ASIDE_PADDING_LEFT = 16;
const PREVIEW_ASIDE_PADDING_RIGHT = 24;
const PREVIEW_ASIDE_PADDING = PREVIEW_ASIDE_PADDING_LEFT + PREVIEW_ASIDE_PADDING_RIGHT;

function PreviewPanel({ project, running, actions, wsBase, token }) {
    const [sessions, setSessions] = useState(() => loadPreviewSessions(project));
    const [active, setActive] = useState('default');
    const [reloadKeys, setReloadKeys] = useState({});
    const [renaming, setRenaming] = useState(null);
    const [adding, setAdding] = useState(false);
    const [error, setError] = useState(null);
    // URL atual de cada aba: o script que o Traefik injeta no iframe
    // (plugin samesitenone) avisa a cada navegação. `srcs` só muda quando
    // o Cockpit manda navegar (barra de endereço / recarregar).
    const [urls, setUrls] = useState(() => loadPreviewUrls(project));
    const [srcs, setSrcs] = useState(urls);
    const [previewState, setPreviewState] = useState('checking');
    const frames = useRef({});
    // Voltar/avançar com histórico próprio por aba (das URLs que o iframe
    // avisa): `history.back()` dentro do iframe mexe no histórico conjunto
    // da página — com várias abas montadas e iframe remontado a cada
    // navegação pela barra, não voltava (ou voltava a aba errada).
    const navHistory = useRef({});
    const [, setHistoryVersion] = useState(0);
    // Agente do preview (public/preview-agent.js): quem espera navegação,
    // quais páginas já carregaram o agente e respostas pendentes.
    const navWaiters = useRef({});
    const agentReady = useRef(new WeakSet());
    const readyWaiters = useRef([]);
    const agentResults = useRef(new Map());
    const bridge = useRef(null);

    useEffect(() => {
        setPreviewState('checking');
        if (!running) return undefined;
        setSrcs(loadPreviewUrls(project));

        const controller = new AbortController();
        const deadline = performance.now() + 30000;
        let timer;
        const probe = async () => {
            try {
                const result = await projectDockerStatus(project.id, { preview: true, signal: controller.signal });
                if (controller.signal.aborted) return;
                if (result.preview_ready) {
                    setPreviewState('ready');
                    return;
                }
            } catch {
                if (controller.signal.aborted) return;
            }
            if (performance.now() < deadline) timer = window.setTimeout(probe, 2000);
            else setPreviewState('unconfirmed');
        };
        probe();

        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [project.id, project.slug, running]);

    useEffect(() => {
        try {
            localStorage.setItem(previewUrlsKey(project), JSON.stringify(urls));
        } catch {
            // idem
        }
    }, [urls]);

    useEffect(() => {
        const onMessage = (e) => {
            if (e.data?.cockpit !== 'nav' || typeof e.data.url !== 'string') return;
            const id = Object.keys(frames.current).find((k) => frames.current[k]?.contentWindow === e.source);
            if (!id) return;
            const url = e.data.url;
            const h = (navHistory.current[id] ??= { stack: [], index: -1, stepping: false });
            if (h.stack[h.index] !== url) {
                if (h.stepping) {
                    h.stack[h.index] = url; // redirecionou depois do voltar/avançar
                } else {
                    h.stack = [...h.stack.slice(0, h.index + 1), url];
                    h.index = h.stack.length - 1;
                }
                setHistoryVersion((v) => v + 1);
            }
            h.stepping = false;
            setUrls((current) => (current[id] === url ? current : { ...current, [id]: url }));
            (navWaiters.current[id] ?? []).splice(0).forEach((resolve) => resolve(url));
        };
        window.addEventListener('message', onMessage);
        return () => window.removeEventListener('message', onMessage);
    }, []);

    useEffect(() => {
        try {
            localStorage.setItem(previewSessionsKey(project), JSON.stringify(sessions));
        } catch {
            // sem storage (aba privada etc.) — abas só não sobrevivem ao reload
        }
    }, [sessions]);

    // Host vem do override (pode ter sido trocado à mão); URL guardada de
    // outro host (o antigo) é descartada.
    const host = project.preview_host ?? `${project.slug}.localhost`;
    const tabs = [
        { id: 'default', name: 'Padrão', url: `http://${host}` },
        ...sessions.map((session) => ({ ...session, url: `http://${session.id}.${host}` })),
    ];
    const sameHost = (url, tab) => {
        try {
            return new URL(url).host === new URL(tab.url).host ? url : undefined;
        } catch {
            return undefined;
        }
    };
    const activeTab = tabs.find((tab) => tab.id === active) ?? tabs[0];
    const currentUrl = sameHost(urls[activeTab.id], activeTab) ?? activeTab.url;
    const shownUrl = currentUrl.startsWith(activeTab.url) ? currentUrl.slice(activeTab.url.length) || '/' : currentUrl;

    const addSession = () => {
        setAdding(true);
        setError(null);
        router.post(route('projects.preview-sessions.store', project.id), {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                // Sempre um número novo, nunca reaproveita — `s1` fechada
                // ainda tem os cookies dela no navegador; reabrir como `s1`
                // traria aquele login de volta em vez de uma sessão limpa.
                const next = Math.max(0, ...sessions.map((session) => Number(session.id.slice(1)))) + 1;
                const session = { id: `s${next}`, name: `sessão ${next}` };
                setSessions((current) => [...current, session]);
                setActive(session.id);
                setRenaming(session.id);
            },
            onError: (errors) => setError(errors.preview ?? 'Não consegui criar a sessão.'),
            onFinish: () => setAdding(false),
        });
    };

    const closeSession = (id) => {
        setSessions((current) => current.filter((session) => session.id !== id));
        setUrls(({ [id]: _, ...rest }) => rest);
        delete navHistory.current[id];
        setSrcs(({ [id]: _, ...rest }) => rest);
        if (active === id) setActive('default');
    };

    const rename = (id, name) => {
        setSessions((current) => current.map((session) => (session.id === id ? { ...session, name: name.trim() || session.name } : session)));
        setRenaming(null);
    };

    const load = (url, tabId = activeTab.id) => {
        setSrcs((current) => ({ ...current, [tabId]: url }));
        setUrls((current) => ({ ...current, [tabId]: url }));
        setReloadKeys((current) => ({ ...current, [tabId]: (current[tabId] ?? 0) + 1 }));
    };

    const reload = () => load(currentUrl);

    const resolveUrl = (value, tab = activeTab) => (/^https?:\/\//i.test(value) ? value : tab.url + (value.startsWith('/') ? value : `/${value}`));

    const go = (input) => {
        const value = input.trim();
        if (!value) return;
        load(resolveUrl(value));
    };

    const activeHistory = navHistory.current[activeTab.id];
    const canBack = (activeHistory?.index ?? 0) > 0;
    const canForward = !!activeHistory && activeHistory.index < activeHistory.stack.length - 1;

    const step = (delta, tabId = activeTab.id) => {
        const h = navHistory.current[tabId];
        const url = h?.stack[h.index + delta];
        if (!url) return false;
        h.index += delta;
        h.stepping = true;
        setHistoryVersion((v) => v + 1);
        load(url, tabId);
        return true;
    };

    // O que o comando do agente precisa do render atual (o WS vive fora dele).
    bridge.current = { tabs, activeTab, urls, load, step, resolveUrl, setActive };

    usePreviewAgentBridge({ project, wsBase, token, bridge, frames, navWaiters, agentReady, readyWaiters, agentResults });

    return (
        <>
            {/* Abas das sessões; embaixo, barra de endereço da aba ativa. */}
            <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '8px' }}>
                <div className="segmented" role="tablist">
                    {tabs.map((tab) => {
                        const isActive = tab.id === activeTab.id;

                        return (
                            <div
                                key={tab.id}
                                role="tab"
                                aria-selected={isActive}
                                className="segmented-item"
                                data-active={isActive}
                                onClick={() => setActive(tab.id)}
                                onDoubleClick={() => tab.id !== 'default' && setRenaming(tab.id)}
                                title={tab.id === 'default' ? tab.url : `${tab.url} — duplo clique pra renomear`}
                            >
                                {renaming === tab.id ? (
                                    <input
                                        autoFocus
                                        defaultValue={tab.name}
                                        onFocus={(e) => e.target.select()}
                                        onBlur={(e) => rename(tab.id, e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') e.target.blur();
                                            if (e.key === 'Escape') setRenaming(null);
                                        }}
                                        onClick={(e) => e.stopPropagation()}
                                        className="tab-rename"
                                    />
                                ) : (
                                    <span>{tab.name}</span>
                                )}
                                {tab.id !== 'default' && (
                                    <span
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            closeSession(tab.id);
                                        }}
                                        className="chip-close"
                                        title="Fechar sessão"
                                    >
                                        ×
                                    </span>
                                )}
                            </div>
                        );
                    })}
                    <button type="button" className="segmented-item" onClick={addSession} disabled={adding} title="Nova sessão isolada (outro login)" aria-label="Nova sessão">
                        {adding ? <Spinner /> : '+'}
                    </button>
                </div>
                <div style={{ marginLeft: 'auto' }}>{actions}</div>
            </div>

            <div className="preview-bar">
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-xs" onClick={() => step(-1)} disabled={!canBack} title="Voltar">←</button>
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-xs" onClick={() => step(1)} disabled={!canForward} title="Avançar">→</button>
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-xs" onClick={reload} title="Recarregar">⟳</button>
                <input
                    key={`${activeTab.id}-${currentUrl}`}
                    className="preview-url mono"
                    defaultValue={shownUrl}
                    spellCheck={false}
                    title={currentUrl}
                    onFocus={(e) => e.target.select()}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') go(e.target.value);
                        if (e.key === 'Escape') { e.target.value = shownUrl; e.target.blur(); }
                    }}
                />
                <a href={currentUrl} target="_blank" rel="noreferrer" className="btn btn-ghost btn-ghost-muted btn-xs" title="Abrir em nova aba">↗</a>
            </div>

            {error && <p style={{ margin: '0 0 8px', fontSize: '12px', color: '#e0a86a' }}>{error}</p>}
            {running && previewState === 'unconfirmed' && <p className="form-hint">Os containers estão ativos. Se o preview ainda não responder, confira a aba Logs.</p>}

            <div className="frame-box">
                {(!running || previewState === 'checking') && (
                    <div className="empty docker-preview-state" role="status">
                        {running ? <><Spinner /> Aguardando o servidor do preview…</> : 'Containers parados'}
                    </div>
                )}
                {/* Todas montadas, só a ativa visível — trocar de aba não recarrega nem perde o que tava na tela. */}
                {running && previewState !== 'checking' && tabs.map((tab) => (
                    <iframe
                        key={`${tab.id}-${reloadKeys[tab.id] ?? 0}`}
                        ref={(el) => { frames.current[tab.id] = el; }}
                        src={sameHost(srcs[tab.id], tab) ?? tab.url}
                        allow="clipboard-read; clipboard-write; fullscreen; microphone; camera"
                        title={`Preview do app — ${tab.name}`}
                        style={{ display: tab.id === activeTab.id ? 'block' : 'none', width: '100%', height: '100%', border: 'none', background: '#fff' }}
                    />
                ))}
            </div>
        </>
    );
}

export default function Terminal({
    project,
    tabs,
    baseBranches,
    repos = [],
    agentSession: initialAgentSession,
    agentRunnerWsUrl,
    hookToken,
    dockerRunning: initialDockerRunning,
    integrations,
    workBoards,
    codeServerUrl,
    claudeAccounts = [],
    claudeAccount,
    githubAccounts = [],
    githubAccount,
}) {
    const [agentSession, setAgentSession] = useState(initialAgentSession);
    // Troca de conta sobe outro `claude` na mesma sessão: remonta o terminal.
    const [reconnect, setReconnect] = useState(0);
    const [terminalState, setTerminalState] = useState('connecting');
    const triedAutoResume = useRef(false);
    const [newInstanceOpen, setNewInstanceOpen] = useState(false);
    // Gerar PR: null = fechado; { repo } = aberto (repo só no espaço monorepo).
    const [pullRequest, setPullRequest] = useState(null);
    const [branch, setBranch] = useState(project.branch);

    // Branch muda por baixo da tela a cada `git checkout` no terminal.
    useEffect(() => {
        setBranch(project.branch);
        const refresh = () => {
            if (document.hidden) return;
            getJson(route('projects.branch', project.id))
                .then((json) => json.branch && setBranch(json.branch))
                .catch(() => {});
        };
        const timer = setInterval(refresh, 5000);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [project.id, project.branch]);

    // Trocou por fora (terminal) — lista de branches "em uso" ficou velha.
    useEffect(() => {
        if (branch !== project.branch) router.reload({ only: ['project', 'baseBranches'] });
    }, [branch]);
    const [previewWidth, setPreviewWidth] = useState(null);
    // Preview recolhível — lembrado por projeto (nem todo projeto tem app
    // web pra mostrar; aí o painel só ocupa espaço com um 404). Relido ao
    // trocar de projeto: o Inertia reaproveita este componente.
    const previewHiddenKey = `cockpit.preview-hidden.${project.id}`;
    const readPreviewHidden = () => {
        try {
            return localStorage.getItem(previewHiddenKey) === '1';
        } catch {
            return false;
        }
    };
    const [previewHidden, setPreviewHidden] = useState(readPreviewHidden);
    const pageUrl = usePage().url;
    useEffect(() => {
        // ?preview=1: o Claude pediu o preview (tools preview_*, ver
        // useCockpitRemote) — abre e lembra aberto; tira o parâmetro da URL.
        const params = new URLSearchParams(window.location.search);
        if (params.get('preview') === '1') {
            try {
                localStorage.setItem(previewHiddenKey, '0');
            } catch {
                // sem storage: vale só nesta visita
            }
            params.delete('preview');
            const rest = params.toString();
            window.history.replaceState(window.history.state, '', window.location.pathname + (rest ? `?${rest}` : ''));
        }
        setPreviewHidden(readPreviewHidden());
    }, [project.id, pageUrl]);
    const togglePreview = () => {
        setPreviewHidden((hidden) => {
            try {
                localStorage.setItem(previewHiddenKey, hidden ? '0' : '1');
            } catch {
                // sem storage: vale só nesta visita
            }
            return !hidden;
        });
    };
    const docker = useProjectDocker(project.id);
    const dockerRunning = docker.running ?? initialDockerRunning;
    const [mode, setMode] = useState('chat');
    const [agentChoice, setAgentChoice] = useState(null);
    const agent = useMemo(() => agentChoice?.project === project.id
        ? agentChoice.agent : projectAgent(project.id), [agentChoice, project.id]);
    const [loadingAgents, setLoadingAgents] = useState(true);
    const [openCodeEnabled, setOpenCodeEnabled] = useState(false);
    const [codexAccounts, setCodexAccounts] = useState([]);
    const [accountChoice, setAccountChoice] = useState(null);
    const [context, setContext] = useState(null);
    const drafts = useRef(new Map());
    const availableAgents = ['claude', ...(openCodeEnabled ? ['opencode'] : []), ...(codexAccounts.length ? ['codex'] : [])];
    const accountKey = `cockpit:codex:account:${project.id}`;
    let savedAccount;
    try { savedAccount = localStorage.getItem(accountKey); } catch { /* Applies to this visit. */ }
    const chosenAccount = accountChoice?.project === project.id ? accountChoice.id : savedAccount;
    const codexAccount = chosenAccount ?? codexAccounts[0]?.id;
    const codexAccountConnected = codexAccounts.some(({ id }) => id === codexAccount);
    const selectAccount = (id) => {
        setAccountChoice({ project: project.id, id });
        try { localStorage.setItem(accountKey, id); } catch { /* Applies to this visit. */ }
    };
    const selectAgent = (next) => {
        if (next === 'codex' && !codexAccountConnected && codexAccounts.length) selectAccount(codexAccounts[0].id);
        rememberProjectAgent(project.id, next);
        setAgentChoice({ project: project.id, agent: next });
        setContext(null);
    };
    const agentPicker = availableAgents.length > 1 || !availableAgents.includes(agent)
        ? <AgentPicker current={agent} agents={availableAgents} onChange={selectAgent} /> : null;
    const useContext = availableAgents.filter((entry) => entry !== agent).length > 0 ? setContext : undefined;
    const draftKey = (target) => JSON.stringify([project.id, target, target === 'codex' ? (codexAccountConnected ? codexAccount : codexAccounts[0]?.id) : null]);
    const currentDraftKey = draftKey(agent);
    const initialText = drafts.current.get(currentDraftKey);
    const onDraftChange = (draft) => {
        if (draft) drafts.current.set(currentDraftKey, draft);
        else drafts.current.delete(currentDraftKey);
    };
    useEffect(() => {
        const controller = new AbortController();
        const load = () => {
            const openCode = getJson(route('settings.opencode'), { signal: controller.signal })
                .then(({ configured }) => setOpenCodeEnabled(configured === true))
                .catch(() => {});
            const codex = getJson(route('settings.codex'), { signal: controller.signal })
                .then(({ enabled, accounts }) => setCodexAccounts(enabled ? accounts.filter(({ connected }) => connected) : []))
                .catch(() => {});
            Promise.all([openCode, codex]).then(() => {
                if (!controller.signal.aborted) setLoadingAgents(false);
            });
        };
        load();
        window.addEventListener('focus', load);
        return () => {
            controller.abort();
            window.removeEventListener('focus', load);
        };
    }, []);
    const [editorOpened, setEditorOpened] = useState(false);
    const [startingTerminal, setStartingTerminal] = useState(false);
    const splitRef = useRef(null);

    // 70% preview / 30% terminal — só o valor INICIAL. Medido contra a
    // largura real da área (não um px fixo, que ficava sempre maior do
    // que devia em telas menores ou maiores) — uma vez só ao montar,
    // arrastar o divisor depois é livre, não trava em 70%. Se abriu
    // recolhido, mede na primeira vez que o preview aparecer.
    useEffect(() => {
        if (!previewHidden && previewWidth === null && splitRef.current) {
            setPreviewWidth(Math.round(splitRef.current.getBoundingClientRect().width * 0.7));
        }
    }, [previewHidden]);
    // Android: largura do conteúdo do preview → largura do painel (+ padding
    // do <aside>), dentro dos mesmos limites do arraste do divisor.
    const fitPreviewToDevice = (contentWidth) => {
        const total = splitRef.current?.getBoundingClientRect().width ?? window.innerWidth;
        const max = Math.max(280, total - 340 - 7);
        setPreviewWidth(Math.min(max, Math.max(280, contentWidth + PREVIEW_ASIDE_PADDING)));
    };
    const agentRunnerHttpUrl = agentRunnerWsUrl.replace(/^ws/, 'http');

    useEffect(() => {
        triedAutoResume.current = false;
        setAgentSession(initialAgentSession);
        setTerminalState('connecting');
    }, [initialAgentSession?.id]);

    useEffect(() => {
        const channel = window.Echo.channel('projects');
        const onUpdated = (event) => {
            setAgentSession((current) =>
                current && current.id === event.agent_session.id
                    ? {
                          ...current,
                          status: event.agent_session.status,
                          files_changed: event.agent_session.files_changed ?? current.files_changed,
                      }
                    : current,
            );
        };
        channel.listen('.agent-session.updated', onUpdated);

        return () => channel.stopListening('.agent-session.updated', onUpdated);
    }, []);

    // Arraste do divisor. Pointer capture prende os eventos no divisor e
    // `is-col-resizing` desliga os iframes (preview/editor): antes, o
    // mouse passando por cima de um iframe sumia com o mousemove (travava)
    // e o mouseup (não parava mais de arrastar).
    const handleResizeStart = (e) => {
        if (e.button !== 0) return;
        e.preventDefault();
        const handle = e.currentTarget;
        const startX = e.clientX;
        const total = splitRef.current?.getBoundingClientRect().width ?? window.innerWidth;
        const startWidth = previewWidth ?? 420;
        const max = Math.max(280, total - 340 - 7); // terminal tem min 340px
        let frame = 0;
        let next = startWidth;

        handle.setPointerCapture(e.pointerId);
        document.body.classList.add('is-col-resizing');

        const onMove = (moveEvent) => {
            next = Math.min(max, Math.max(280, startWidth + startX - moveEvent.clientX));
            if (!frame) {
                frame = requestAnimationFrame(() => {
                    frame = 0;
                    setPreviewWidth(next);
                });
            }
        };
        const onEnd = () => {
            cancelAnimationFrame(frame);
            setPreviewWidth(next);
            document.body.classList.remove('is-col-resizing');
            handle.removeEventListener('pointermove', onMove);
            handle.removeEventListener('pointerup', onEnd);
            handle.removeEventListener('pointercancel', onEnd);
            handle.removeEventListener('lostpointercapture', onEnd);
            window.removeEventListener('blur', onEnd);
        };
        handle.addEventListener('pointermove', onMove);
        handle.addEventListener('pointerup', onEnd);
        handle.addEventListener('pointercancel', onEnd);
        handle.addEventListener('lostpointercapture', onEnd);
        window.addEventListener('blur', onEnd);
    };

    // Conecta só depois que o servidor subiu o `claude`: conectar antes
    // dava "sem processo" e exigia um segundo clique em Reconectar.
    const startTerminal = () => {
        setStartingTerminal(true);
        router.post(route('sessions.start', project.id), {}, {
            preserveScroll: true,
            onFinish: () => {
                setStartingTerminal(false);
                setTerminalState('connecting');
                setReconnect((n) => n + 1);
            },
        });
    };

    const resumeStoppedTerminal = () => {
        setTerminalState('not_running');
        if (triedAutoResume.current) return;
        triedAutoResume.current = true;
        startTerminal();
    };

    const notConnected = terminalState !== 'connecting';

    // Frente e branch entram no breadcrumb do topo, depois do espaço.
    const crumbs = (
        <>
            <span className="crumb-sep">/</span>
            <FrontPicker tabs={tabs} currentId={project.id} onNew={project.monorepo ? undefined : () => setNewInstanceOpen(true)} />
            {project.monorepo && (
                <>
                    <span className="crumb-sep">/</span>
                    <RepoPicker repos={repos} onPullRequest={(repo) => setPullRequest({ repo })} />
                </>
            )}
            {branch && (
                <>
                    <span className="crumb-sep">/</span>
                    <BranchPicker project={project} branch={branch} baseBranches={baseBranches} />
                </>
            )}
        </>
    );

    return (
        <AuthenticatedLayout crumbs={crumbs}>
            <Head title={project.name} />

            <div style={{ display: 'flex', flexDirection: 'column', height: '100%', minWidth: 0 }}>
                <div ref={splitRef} style={{ display: 'flex', flex: 1, minHeight: 0 }}>
                    <div style={{ flex: 1, display: 'flex', flexDirection: 'column', padding: previewHidden ? '14px 24px 16px 24px' : '14px 18px 16px 24px', minWidth: '340px' }}>
                        <div className="pane-head">
                            <div className="segmented" role="tablist">
                                {[
                                    ['chat', 'Chat'],
                                    ['tasks', 'Tarefas'],
                                    ['editor', 'Editor'],
                                    ['logs', 'Logs'],
                                    ['env', 'Environment'],
                                ].map(([value, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        role="tab"
                                        aria-selected={mode === value}
                                        className="segmented-item"
                                        data-active={mode === value}
                                        onClick={() => {
                                            if (value === 'editor') setEditorOpened(true);
                                            setMode(value);
                                        }}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                            <div className="pane-actions">
                                <button
                                    type="button"
                                    className="topbar-icon-btn"
                                    onClick={togglePreview}
                                    aria-pressed={!previewHidden}
                                    title={previewHidden ? 'Mostrar preview' : 'Esconder preview'}
                                    aria-label={previewHidden ? 'Mostrar preview' : 'Esconder preview'}
                                >
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                        <rect x="3" y="4" width="18" height="16" rx="2" />
                                        <line x1="15" y1="4" x2="15" y2="20" />
                                        {!previewHidden && <rect x="15" y="4" width="6" height="16" rx="1" fill="currentColor" stroke="none" opacity="0.35" />}
                                    </svg>
                                </button>
                                {/* Preview escondido: Iniciar/Parar containers vem pra cá. */}
                                {previewHidden && <DockerToggle {...docker} />}
                                <ProjectActionsMenu project={project} onPullRequest={() => setPullRequest({ repo: null })} />
                            </div>
                        </div>
                        {docker.error && (
                            <div className="callout callout-danger docker-operation-error" role="alert">
                                <span className="callout-body">{docker.error}</span>
                                {mode !== 'logs' && <button type="button" className="btn btn-secondary btn-sm" onClick={() => setMode('logs')}>Ver logs</button>}
                            </div>
                        )}

                        {editorOpened && (
                            <div className="frame-box" hidden={mode !== 'editor'}>
                                <iframe
                                    src={`${codeServerUrl}/?folder=${encodeURIComponent(project.path)}`}
                                    title="Editor"
                                    allow="clipboard-read; clipboard-write"
                                    style={{ width: '100%', height: '100%', border: 'none', background: '#1e1e1e' }}
                                />
                            </div>
                        )}

                        {mode === 'editor' ? null : mode === 'env' ? (
                            <EnvironmentPanel project={project} />
                        ) : mode === 'logs' ? (
                            <ContainerLogs project={project} />
                        ) : mode === 'tasks' ? (
                            <TasksPanel project={project} integrations={integrations} workBoards={workBoards} onItemStarted={() => { selectAgent('claude'); setMode('chat'); }} />
                        ) : (
                            <>
                                {((githubAccount && githubAccounts.length > 1) || (agent === 'claude' && agentSession && notConnected)) && (
                                    <div className="term-head">
                                        <div style={{ marginLeft: 'auto', display: 'flex', alignItems: 'center', gap: '8px' }}>
                                            {githubAccount && githubAccounts.length > 1 && (
                                                <AccountPicker
                                                    project={project} accounts={githubAccounts} current={githubAccount}
                                                    endpoint="projects.github-account" reloadKey="githubAccount"
                                                    title="Conta do GitHub neste projeto (gh, PR)" primaryLabel="Padrão" icon={GitHubIcon}
                                                    onSwitched={() => { setTerminalState('connecting'); setReconnect((n) => n + 1); }}
                                                />
                                            )}
                                            {agent === 'claude' && agentSession && notConnected && (
                                                <button type="button" className="btn btn-secondary btn-sm" onClick={startTerminal} disabled={startingTerminal}>
                                                    {startingTerminal ? <Spinner /> : 'Reconectar'}
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                )}
                                {agent !== 'claude' ? (
                                    <div className="term-body">
                                        {availableAgents.includes(agent) && (agent !== 'codex' || codexAccountConnected) ? (
                                            <ChatView
                                                key={`${project.path}:${agent}:${agent === 'codex' ? codexAccount : ''}`}
                                                agent={agent}
                                                account={agent === 'codex' ? codexAccount : undefined}
                                                project={project}
                                                wsUrl={`${agentRunnerWsUrl}/ws/chat/v1/${agent}?${new URLSearchParams({
                                                    token: hookToken, directory: project.path, ...(agent === 'codex' ? { account: codexAccount } : {}),
                                                })}`}
                                                dictateUrl={`${agentRunnerWsUrl}/ws/dictate/opencode?${new URLSearchParams({ token: hookToken, language: 'pt' })}`}
                                                agentPicker={agentPicker}
                                                codexAccounts={codexAccounts}
                                                onCodexAccountChange={selectAccount}
                                                initialText={initialText}
                                                onDraftChange={onDraftChange}
                                                onContext={useContext}
                                            />
                                        ) : loadingAgents ? <div className="empty">Carregando agente…</div> : <div className="empty">
                                            <span>Conecte uma conta em Configurações ou selecione outro agente.</span>
                                            {agentPicker}
                                        </div>}
                                    </div>
                                ) : !agentSession ? (
                                    <div className="empty" style={{ flex: 1, justifyContent: 'center' }}>
                                        <span>Nenhuma sessão do Claude iniciada nesta pasta.</span>
                                        {agentPicker}
                                        <button type="button" className="btn btn-primary" onClick={startTerminal} disabled={startingTerminal}>
                                            {startingTerminal ? <Spinner /> : 'Iniciar Claude'}
                                        </button>
                                    </div>
                                ) : (
                                        <div className="term-body">
                                            {!notConnected && (
                                                <AgentView
                                                    versioned
                                                    key={`${agentSession.id}-${reconnect}`}
                                                    wsBase={agentRunnerWsUrl}
                                                    sessionId={agentSession.id}
                                                    project={project}
                                                    onContext={useContext}
                                                    agentPicker={agentPicker}
                                                    initialText={initialText}
                                                    onDraftChange={onDraftChange}
                                                    claudeAccounts={claudeAccounts}
                                                    claudeAccount={claudeAccount}
                                                    onAccountSwitched={() => { setTerminalState('connecting'); setReconnect((n) => n + 1); }}
                                                    agentRunnerHttpUrl={agentRunnerHttpUrl}
                                                    hookToken={hookToken}
                                                    projectPath={project.path}
                                                    onNotRunning={resumeStoppedTerminal}
                                                    onExit={() => setTerminalState('exited')}
                                                    onReady={() => { triedAutoResume.current = false; }}
                                                    onDisconnected={() => setTerminalState('disconnected')}
                                                />
                                            )}
                                            {notConnected && (
                                                <div style={{ height: '100%', display: 'flex', alignItems: 'center', justifyContent: 'center', flexDirection: 'column', gap: '12px', fontSize: '13px', padding: '0 24px', textAlign: 'center' }} className="text-muted">
                                                    <span>{startingTerminal ? 'Retomando a sessão do Claude…' : (
                                                        <>
                                                            {terminalState === 'exited' && 'A sessão do Claude terminou. '}
                                                            {terminalState === 'disconnected' && 'A conexão com o runner caiu. '}
                                                            {terminalState === 'not_running' && 'Não consegui retomar a sessão do Claude. '}
                                                            Clica em "Reconectar" pra continuar de onde parou.
                                                        </>
                                                    )}</span>
                                                    {agentPicker}
                                                </div>
                                            )}
                                        </div>
                                )}
                                {context && useContext && (
                                    <TransferContext excerpts={context} source={agent} agents={availableAgents.filter((entry) => entry !== agent)}
                                        onClose={() => setContext(null)}
                                        onTransfer={(destination, text) => {
                                            if (!text) return;
                                            selectAgent(destination);
                                            const key = draftKey(destination);
                                            drafts.current.set(key, [drafts.current.get(key), text].filter(Boolean).join('\n\n'));
                                        }} />
                                )}
                            </>
                        )}
                    </div>

                    {!previewHidden && (
                        <>
                            <div
                                className="resize-handle"
                                onPointerDown={handleResizeStart}
                            >
                                <div></div>
                            </div>

                            <aside style={{ width: `${previewWidth ?? 420}px`, flex: 'none', padding: `14px ${PREVIEW_ASIDE_PADDING_RIGHT}px 16px ${PREVIEW_ASIDE_PADDING_LEFT}px`, display: 'flex', flexDirection: 'column', overflow: 'auto' }}>
                                {project.stack === 'android' ? (
                                    <AndroidPreview project={project} running={dockerRunning} onFitWidth={fitPreviewToDevice} actions={<DockerToggle {...docker} />} />
                                ) : (
                                    <PreviewPanel key={project.id} project={project} running={dockerRunning} wsBase={agentRunnerWsUrl} token={hookToken} actions={<DockerToggle {...docker} />} />
                                )}
                            </aside>
                        </>
                    )}
                </div>
            </div>

            {pullRequest && <PullRequestEntry project={project} repos={repos} repo={pullRequest.repo} onClose={() => setPullRequest(null)} />}
            <NewInstanceDialog project={{ id: tabs.rootId }} baseBranches={baseBranches} open={newInstanceOpen} onClose={() => setNewInstanceOpen(false)} />
        </AuthenticatedLayout>
    );
}
