import ClaudeLoginPanel from '@/Components/ClaudeLoginPanel';
import Spinner from '@/Components/Spinner';
import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import { applySessionUpdate, folders as foldersOf, spaceStatus, STATUS_LABEL } from '@/Components/sidebar/spaces';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

// Ordem dos contadores do topo — quem precisa de você primeiro.
const PRIORITY = ['needs_input', 'awaiting_review', 'running', 'idle'];

function statusLabel(status) {
    return STATUS_LABEL[status] ?? STATUS_LABEL.idle;
}

function timeAgo(isoDate) {
    if (!isoDate) return null;
    const seconds = Math.floor((Date.now() - new Date(isoDate).getTime()) / 1000);
    if (seconds < 60) return 'agora';
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) return `há ${minutes} min`;
    const hours = Math.floor(minutes / 60);
    if (hours < 24) return `há ${hours} h`;
    return `há ${Math.floor(hours / 24)} d`;
}

function latestUpdate(space) {
    return foldersOf(space)
        .map((f) => f.updated_at)
        .filter(Boolean)
        .sort()
        .pop();
}

function StatusLabel({ status }) {
    return (
        <span className="status-label" data-status={status}>
            <span className="status-dot" data-status={status} />
            {statusLabel(status)}
        </span>
    );
}

function FrontRow({ folder, main = false }) {
    return (
        <Link href={route('projects.show', folder.id)} className="front-row">
            <span className="status-dot" data-status={folder.status} title={statusLabel(folder.status)} />
            <span className="front-name">
                <strong className="truncate-1">{main ? 'Principal' : folder.name}</strong>
                {folder.branch && <span className="front-branch mono truncate-1">{folder.branch}</span>}
            </span>
            <span className="front-side">
                <StatusLabel status={folder.status} />
                <span className="front-time">{timeAgo(folder.updated_at) ?? ''}</span>
            </span>
        </Link>
    );
}

function SpaceItem({ space }) {
    const status = spaceStatus(space);
    const fronts = space.instances?.length ?? 0;
    const updated = timeAgo(latestUpdate(space));
    const active = foldersOf(space).filter((f) => f.status && f.status !== 'idle').length;

    return (
        <AccordionItem value={String(space.id)}>
            <AccordionTrigger
                actions={
                    <Link href={route('projects.show', space.id)} className="btn btn-ghost btn-sm" title={`Abrir ${space.name}`}>
                        Abrir
                    </Link>
                }
            >
                <span className="dash-space-trigger">
                    <SpaceAvatar name={space.name} size={34} />
                    <span style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                        <span className="dash-space-name truncate-1">{space.name}</span>
                        <span className="dash-space-meta">
                            <span className="mono">{space.slug}</span>
                            <span>·</span>
                            <span>{fronts === 0 ? 'só a principal' : `${fronts} ${fronts === 1 ? 'frente' : 'frentes'} de trabalho`}</span>
                            {updated && (
                                <>
                                    <span>·</span>
                                    <span>{updated}</span>
                                </>
                            )}
                        </span>
                    </span>
                    <span className="dash-space-status">
                        {active > 1 && <span className="tag tag-neutral">{active} ativas</span>}
                        <StatusLabel status={status} />
                    </span>
                </span>
            </AccordionTrigger>
            <AccordionContent>
                <div className="front-list">
                    <FrontRow folder={space} main />
                    {(space.instances ?? []).map((instance) => (
                        <FrontRow key={instance.id} folder={instance} />
                    ))}
                </div>
            </AccordionContent>
        </AccordionItem>
    );
}

export default function Dashboard({ candidates: initialCandidates, claudeLogin }) {
    // Árvore de espaços = prop compartilhada `spaces` (a mesma da lateral).
    const { spaces } = usePage().props;
    const [projects, setProjects] = useState(spaces);
    useEffect(() => setProjects(spaces), [spaces]);
    const [candidates, setCandidates] = useState(initialCandidates);
    const [refreshing, setRefreshing] = useState(false);
    const [pendingCandidateId, setPendingCandidateId] = useState(null);

    useEffect(() => {
        const channel = window.Echo.channel('projects');

        const onUpdated = (event) => {
            setProjects((current) =>
                applySessionUpdate(current, event.project_id, event.agent_session),
            );
        };
        const onDiscovered = (event) => {
            setProjects((current) =>
                current.some((project) => project.id === event.project.id)
                    ? current
                    : [...current, event.project],
            );
        };
        const onCandidate = (event) => {
            setCandidates((current) =>
                current.some((candidate) => candidate.id === event.candidate.id)
                    ? current
                    : [...current, event.candidate],
            );
        };

        channel.listen('.agent-session.updated', onUpdated);
        channel.listen('.project.discovered', onDiscovered);
        channel.listen('.project.candidate.found', onCandidate);

        return () => {
            // Não leaveChannel: a sidebar (layout) escuta o mesmo canal.
            channel.stopListening('.agent-session.updated', onUpdated);
            channel.stopListening('.project.discovered', onDiscovered);
            channel.stopListening('.project.candidate.found', onCandidate);
        };
    }, []);

    function confirmCandidate(candidate) {
        setPendingCandidateId(candidate.id);
        router.post(route('discovered-projects.confirm', candidate.id), {}, {
            onSuccess: () => setCandidates((current) => current.filter((c) => c.id !== candidate.id)),
            onFinish: () => setPendingCandidateId(null),
        });
    }

    function dismissCandidate(candidate) {
        setPendingCandidateId(candidate.id);
        router.post(route('discovered-projects.dismiss', candidate.id), {}, {
            preserveScroll: true,
            onSuccess: () => setCandidates((current) => current.filter((c) => c.id !== candidate.id)),
            onFinish: () => setPendingCandidateId(null),
        });
    }

    function refresh() {
        setRefreshing(true);
        router.reload({
            only: ['spaces', 'candidates'],
            onSuccess: (page) => setCandidates(page.props.candidates),
            onFinish: () => setRefreshing(false),
        });
    }

    // Contagem por status somando todas as pastas (principal + frentes).
    const folders = projects.flatMap(foldersOf);
    const counts = folders.reduce((acc, f) => ({ ...acc, [f.status ?? 'idle']: (acc[f.status ?? 'idle'] ?? 0) + 1 }), {});
    const frontsTotal = folders.length - projects.length;

    // Abre de cara os espaços com algo acontecendo; ociosos ficam fechados.
    const [openSpaces] = useState(() =>
        spaces.filter((p) => spaceStatus(p) !== 'idle' || (p.instances?.length ?? 0) > 0).map((p) => String(p.id)),
    );

    return (
        <AuthenticatedLayout>
            <Head title="Espaços" />

            <div className="page">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Espaços</h1>
                        <p className="page-subtitle">
                            {projects.length} {projects.length === 1 ? 'espaço' : 'espaços'} · {frontsTotal}{' '}
                            {frontsTotal === 1 ? 'frente de trabalho' : 'frentes de trabalho'} — detectados pelos containers em execução ou criados aqui.
                        </p>
                    </div>
                    <div className="page-actions">
                        <button type="button" className="btn btn-secondary" onClick={refresh} disabled={refreshing}>
                            {refreshing ? <Spinner /> : 'Atualizar'}
                        </button>
                        <Link href={route('projects.new')} className="btn btn-primary">+ Novo espaço</Link>
                    </div>
                </header>

                {claudeLogin && <ClaudeLoginPanel wsUrl={claudeLogin.wsUrl} />}

                {folders.length > 0 && (
                    <div className="stat-strip">
                        {PRIORITY.map((status) => (
                            <div key={status} className="stat" data-zero={!counts[status]}>
                                <StatusLabel status={status} />
                                <span className="stat-value">{counts[status] ?? 0}</span>
                            </div>
                        ))}
                    </div>
                )}

                {candidates.length > 0 && (
                    <section style={{ marginBottom: '24px' }}>
                        <h6 className="section-label">
                            Encontrados no disco <span className="count">{candidates.length}</span>
                        </h6>
                        <div className="panel">
                            {candidates.map((candidate) => {
                                const busy = pendingCandidateId === candidate.id;

                                return (
                                    <div key={candidate.id} className="candidate-row">
                                        <span className="status-dot" data-status="awaiting_review" />
                                        <div style={{ flex: 1, minWidth: 0 }}>
                                            <p style={{ margin: 0, fontSize: '14px' }}>
                                                Novo espaço encontrado: <strong style={{ fontWeight: 500 }}>{candidate.name}</strong>
                                            </p>
                                            <p className="muted mono truncate-1" style={{ margin: 0, fontSize: '12px' }}>{candidate.path}</p>
                                        </div>
                                        <div className="row" style={{ flex: 'none' }}>
                                            <button type="button" className="btn btn-secondary" onClick={() => dismissCandidate(candidate)} disabled={busy}>
                                                Ignorar
                                            </button>
                                            <button type="button" className="btn btn-primary" onClick={() => confirmCandidate(candidate)} disabled={busy}>
                                                {busy ? <Spinner /> : 'Adicionar'}
                                            </button>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                )}

                {projects.length === 0 ? (
                    <div className="empty">
                        <span>Nenhum espaço ainda.</span>
                        <span style={{ fontSize: '12.5px' }}>Crie um a partir de um template ou clonando do GitHub.</span>
                        <Link href={route('projects.new')} className="btn btn-primary" style={{ marginTop: '6px' }}>+ Novo espaço</Link>
                    </div>
                ) : (
                    <Accordion type="multiple" variant="bordered" indicator="chevron" defaultValue={openSpaces}>
                        {projects.map((space) => (
                            <SpaceItem key={space.id} space={space} />
                        ))}
                    </Accordion>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
