import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import { Link } from '@inertiajs/react';
import SpaceAvatar from './SpaceAvatar';
import { activeCount, folderRows, folders, folderStatus, spaceLead, spaceStatus, statusText } from './spaces';

function FolderRow({ folder, label, sub, current, onNavigate, depth = 0, member = false }) {
    return (
        <Link
            href={route('projects.show', folder.id)}
            onClick={onNavigate}
            className="space-folder"
            data-current={current ? '' : undefined}
            data-depth={depth || undefined}
            data-member={member ? '' : undefined}
            title={`${label}${sub ? ` · ${sub}` : ''} — ${statusText(folder)}`}
        >
            <span className="status-dot" data-status={folderStatus(folder)} />
            <span className="space-folder-label">{label}</span>
            {folderStatus(folder) === 'running' && folder.activity
                ? <span className="space-folder-sub space-folder-activity">{folder.activity}</span>
                : sub && <span className="space-folder-sub">{sub}</span>}
        </Link>
    );
}

/**
 * Árvore Espaço → pastas (principal + instâncias). Usada na lateral
 * (fixa, estado aberto salvo) e no flyout do hover.
 */
function PinButton({ pinned, onClick }) {
    return (
        <button
            type="button"
            className="space-pin"
            data-pinned={pinned ? '' : undefined}
            onClick={(e) => {
                e.stopPropagation();
                onClick();
            }}
            title={pinned ? 'Desafixar da lateral' : 'Fixar na lateral'}
            aria-pressed={pinned}
        >
            <svg width="13" height="13" viewBox="0 0 24 24" fill={pinned ? 'currentColor' : 'none'} stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                <path d="M12 17v5" />
                <path d="M9 3h6l-1 6 4 4H6l4-4-1-6z" />
            </svg>
        </button>
    );
}

export default function SpaceTree({ spaces, value, onValueChange, currentId, onNavigate, emptyHint = true, pinned, onTogglePin }) {
    if (spaces.length === 0) {
        return emptyHint ? <p className="space-empty">Nenhum espaço ainda.</p> : null;
    }

    return (
        <Accordion type="multiple" variant="ghost" indicator="arrow" value={value} onValueChange={onValueChange} className="space-tree">
            {spaces.map((space) => {
                const status = spaceStatus(space);
                const active = activeCount(space);
                const containsCurrent = currentId != null && folders(space).some((f) => f.id === currentId);

                return (
                    <AccordionItem key={space.id} value={String(space.id)}>
                        <AccordionTrigger
                            className={containsCurrent ? 'space-trigger is-current' : 'space-trigger'}
                            actions={
                                <>
                                    {onTogglePin && <PinButton pinned={pinned?.includes(String(space.id))} onClick={() => onTogglePin(space.id)} />}
                                    {active > 0 && <span className="space-count" title={`${active} com agente ativo`}>{active}</span>}
                                    <span className="status-dot" data-status={status} title={statusText(spaceLead(space))} />
                                </>
                            }
                        >
                            <SpaceAvatar name={space.name} size={18} />
                            <span className="space-name">{space.name}</span>
                        </AccordionTrigger>
                        <AccordionContent>
                            <div className="space-folders">
                                {folderRows(space).map((row) => (
                                    <FolderRow
                                        key={row.folder.id}
                                        folder={row.folder}
                                        label={row.label}
                                        sub={row.sub}
                                        depth={row.depth}
                                        member={row.member}
                                        current={row.folder.id === currentId}
                                        onNavigate={onNavigate}
                                    />
                                ))}
                            </div>
                        </AccordionContent>
                    </AccordionItem>
                );
            })}
        </Accordion>
    );
}
