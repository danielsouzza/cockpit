import { BranchIcon, ChevronDownIcon } from '@/Components/ui/icons';
import { Link } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useState } from 'react';

const changesText = (n) => (n === 0 ? 'limpo' : n === 1 ? '1 alteração' : `${n} alterações`);

/**
 * Espaço monorepo (pasta sem .git com repositórios dentro): no lugar do
 * seletor de branch, a lista dos repositórios com a branch e as
 * alterações de cada um, "Gerar PR" daquele repositório e, se ele estiver
 * cadastrado como projeto, o atalho pro espaço dele.
 */
export default function RepoPicker({ repos, onPullRequest }) {
    const [open, setOpen] = useState(false);
    const dirty = repos.filter((r) => r.changes > 0).length;

    return (
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>
                <button type="button" className="crumb-btn" title="Repositórios dentro deste espaço">
                    <BranchIcon />
                    <span className="crumb-text">Repositórios</span>
                    <span className="front-count">{repos.length}</span>
                    {dirty > 0 && <span className="repo-dirty" title={`${dirty} com alterações`} />}
                    <ChevronDownIcon />
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={8} collisionPadding={12} className="flyout repo-flyout">
                    <div className="flyout-head">
                        <span className="flyout-title">Repositórios do espaço</span>
                    </div>
                    <div className="flyout-body">
                        {repos.length === 0 && <p className="space-empty">Nenhuma subpasta com .git aqui.</p>}
                        {repos.map((repo) => (
                            <div key={repo.name} className="repo-item">
                                <span className="repo-item-text">
                                    <span className="repo-item-name">{repo.name}</span>
                                    <span className="front-item-branch">
                                        {repo.branch ?? 'sem branch'} · <span data-dirty={repo.changes > 0 ? '' : undefined}>{changesText(repo.changes)}</span>
                                    </span>
                                </span>
                                <span className="repo-item-actions">
                                    {repo.project_id && (
                                        <Link href={route('projects.show', repo.project_id)} className="btn btn-ghost btn-sm" onClick={() => setOpen(false)} title="Abrir o espaço deste repositório">
                                            Abrir
                                        </Link>
                                    )}
                                    <button
                                        type="button"
                                        className="btn btn-secondary btn-sm"
                                        onClick={() => {
                                            setOpen(false);
                                            onPullRequest(repo.name);
                                        }}
                                    >
                                        Gerar PR
                                    </button>
                                </span>
                            </div>
                        ))}
                    </div>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
