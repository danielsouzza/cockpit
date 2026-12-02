import ClaudeLoginPanel from '@/Components/ClaudeLoginPanel';
import Spinner from '@/Components/Spinner';
import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import { RenameDialog } from '@/Components/workspace/ProjectActionsMenu';
import { applySessionUpdate, folderRows, folderStatus, folders as foldersOf, spaceLead, spaceStatus, statusText, STATUS_LABEL } from '@/Components/sidebar/spaces';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

// Contadores do topo.
const STAT_STATUSES = ['running', 'idle', 'stopped'];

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

function StatusLabel({ status, text }) {
    return (
        <span className="status-label" data-status={status} title={text ?? statusLabel(status)}>
            <span className="status-dot" data-status={status} />
            <span className="truncate-1">{text ?? statusLabel(status)}</span>
        </span>
    );
}

function FrontRow({ folder, main = false }) {
    return (
        <Link href={route('projects.show', folder.id)} className="front-row">
            <span className="status-dot" data-status={folderStatus(folder)} title={statusText(folder)} />
            <span className="front-name">
                <strong className="truncate-1">{main ? 'Principal' : folder.name}</strong>
                {folder.branch && <span className="front-branch mono truncate-1">{folder.branch}</span>}
            </span>
            <span className="front-side">
                <StatusLabel status={folderStatus(folder)} text={statusText(folder)} />
                <span className="front-time">{timeAgo(folder.updated_at) ?? ''}</span>
            </span>
        </Link>
    );
}

function SpaceItem({ space }) {
    const status = spaceStatus(space);
    const fronts = space.instances?.length ?? 0;
    const updated = timeAgo(latestUpdate(space));
    const active = foldersOf(space).filter((f) => ['running', 'needs_input'].includes(f.status)).length;
    const [renaming, setRenaming] = useState(false);

    return (
        <>
        {renaming && <RenameDialog project={space} onClose={() => setRenaming(false)} />}
        <AccordionItem value={String(space.id)}>
            <AccordionTrigger
                actions={
                    <>
                        <button
                            type="button" className="btn btn-ghost btn-sm" title={`Renomear ${space.name}`} aria-label={`Renomear ${space.name}`}
                            onClick={(e) => { e.stopPropagation(); setRenaming(true); }}
                        >
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>
                        </button>
                        <Link href={route('projects.show', space.id)} className="btn btn-ghost btn-sm" title={`Abrir ${space.name}`}>
                            Abrir
                        </Link>
                    </>
                }
            >
                <span className="dash-space-trigger">
                    <SpaceAvatar name={space.name} size={34} />
                    <span style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                        <span className="dash-space-name truncate-1">{space.name}</span>
                        <span className="dash-space-meta">
                            <span className="mono">{space.slug}</span>
                            <span>·</span>
                            <span>
                                {space.monorepo
                                    ? `monorepo${space.members?.length ? ` · ${space.members.length} ${space.members.length === 1 ? 'projeto' : 'projetos'} dentro` : ''}`
                                    : fronts === 0
                                      ? 'só a principal'
                                      : `${fronts} ${fronts === 1 ? 'frente' : 'frentes'} de trabalho`}
                            </span>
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
                        <StatusLabel status={status} text={statusText(spaceLead(space))} />
                    </span>
                </span>
            </AccordionTrigger>
            <AccordionContent>
                <div className="front-list">
                    {folderRows(space).map((row) => (
                        <FrontRow key={row.folder.id} folder={row.folder} main={row.folder.id === space.id} />
                    ))}
                </div>
            </AccordionContent>
        </AccordionItem>
        </>
    );
}

export default function Dashboard({ claudeLogin }) {
    // Árvore de espaços = prop compartilhada `spaces` (a mesma do topo).
    const { spaces } = usePage().props;
    const [projects, setProjects] = useState(spaces);
    useEffect(() => setProjects(spaces), [spaces]);
    const [refreshing, setRefreshing] = useState(false);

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

        channel.listen('.agent-session.updated', onUpdated);
        channel.listen('.project.discovered', onDiscovered);

        return () => {
            // Não leaveChannel: o layout escuta o mesmo canal.
            channel.stopListening('.agent-session.updated', onUpdated);
            channel.stopListening('.project.discovered', onDiscovered);
        };
    }, []);

    function refresh() {
        setRefreshing(true);
        router.reload({
            only: ['spaces'],
            onFinish: () => setRefreshing(false),
        });
    }

    // Contagem por status somando todas as pastas (principal + frentes).
    const folders = projects.flatMap(foldersOf);
    const counts = folders.reduce((acc, f) => ({ ...acc, [folderStatus(f)]: (acc[folderStatus(f)] ?? 0) + 1 }), {});
    const frontsTotal = folders.length - projects.length;

    // Abre de cara os espaços com algo acontecendo; ociosos ficam fechados.
    const [openSpaces] = useState(() =>
        spaces.filter((p) => spaceStatus(p) !== 'idle' || (p.instances?.length ?? 0) > 0 || (p.members?.length ?? 0) > 0).map((p) => String(p.id)),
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
                            {frontsTotal === 1 ? 'frente de trabalho' : 'frentes de trabalho'}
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
                        {STAT_STATUSES.map((status) => (
                            <div key={status} className="stat" data-zero={!counts[status]}>
                                <StatusLabel status={status} />
                                <span className="stat-value">{counts[status] ?? 0}</span>
                            </div>
                        ))}
                    </div>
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
