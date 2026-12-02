import { STATUS_LABEL } from '@/Components/sidebar/spaces';
import { CheckIcon, ChevronDownIcon, PlusIcon } from '@/Components/ui/icons';
import { Link } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useState } from 'react';


const label = (tab) => (tab.is_worktree ? tab.label : 'Principal');

/**
 * Frentes de trabalho do espaço (principal + worktrees) num dropdown,
 * igual ao seletor de espaços do topo: o botão mostra a frente atual,
 * a lista troca entre elas e o + cria uma nova (git worktree). Sem
 * `onNew` (espaço monorepo), não há como criar frente aqui.
 */
export default function FrontPicker({ tabs, currentId, onNew }) {
    const [open, setOpen] = useState(false);
    const current = tabs.items.find((t) => t.id === currentId) ?? tabs.items[0];

    return (
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>
                <button type="button" className="crumb-btn front-trigger" title="Trocar de frente de trabalho">
                    <span className="status-dot" data-status={current.status} />
                    <span className="crumb-text" data-mono={current.is_worktree}>{label(current)}</span>
                    {tabs.items.length > 1 && <span className="front-count">{tabs.items.length}</span>}
                    <ChevronDownIcon />
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={8} collisionPadding={12} className="flyout">
                    <div className="flyout-head">
                        <span className="flyout-title">Frentes de trabalho</span>
                        {onNew && (
                            <button
                                type="button" className="flyout-icon-btn" title="Nova frente (git worktree)"
                                onClick={() => { setOpen(false); onNew(); }}
                            >
                                <PlusIcon />
                            </button>
                        )}
                    </div>

                    <div className="flyout-body">
                        {tabs.items.map((tab) => (
                            <Link
                                key={tab.id}
                                href={route('projects.show', tab.id)}
                                className="front-item"
                                data-active={tab.id === current.id}
                                onClick={() => setOpen(false)}
                            >
                                <span className="status-dot" data-status={tab.status} title={STATUS_LABEL[tab.status] ?? tab.status} />
                                <span className="front-item-text">
                                    <span className="front-item-name" data-mono={tab.is_worktree}>{label(tab)}</span>
                                    {tab.branch && <span className="front-item-branch">{tab.branch}</span>}
                                </span>
                                {tab.id === current.id && (
                                    <CheckIcon style={{ color: 'var(--color-accent-300)' }} />
                                )}
                            </Link>
                        ))}
                    </div>

                    {onNew ? (
                        <button type="button" className="flyout-foot front-new" onClick={() => { setOpen(false); onNew(); }}>
                            + Nova frente
                        </button>
                    ) : (
                        // Espaço monorepo: a frente é de cada repositório, não da raiz.
                        <p className="flyout-foot front-new-hint">Frentes: crie no espaço de cada repositório.</p>
                    )}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
