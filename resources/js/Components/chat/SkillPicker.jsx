import * as Popover from '@radix-ui/react-popover';
import { useState } from 'react';

export async function readSkillJson(url) {
    const response = await fetch(url, { headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error('Não foi possível carregar as skills.');
    return response.json();
}

export default function SkillPicker({ selected, setSelected, pending, setPending, disabled }) {
    const [open, setOpen] = useState(false);
    const [skills, setSkills] = useState([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const changeOpen = async (next) => {
        setOpen(next);
        if (!next) return;
        setLoading(true);
        setError('');
        try {
            setSkills(await readSkillJson(route('skills.catalog')));
        } catch (failure) {
            setError(failure.message);
        } finally {
            setLoading(false);
        }
    };

    const toggle = async (id) => {
        setError('');
        if (selected.some((item) => item.id === id)) {
            setSelected((current) => current.filter((item) => item.id !== id));
            return;
        }
        setPending(true);
        try {
            const skill = await readSkillJson(route('skills.show', id));
            setSelected((current) => [...current, skill]);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setPending(false);
        }
    };

    const label = selected.length === 1 ? selected[0].name : selected.length ? selected.length + ' skills' : 'Skills';

    return (
        <Popover.Root open={open} onOpenChange={changeOpen}>
            <Popover.Trigger asChild>
                <button type="button" className="cc-mode-btn cc-skill-btn" disabled={disabled}
                    title={selected.map((item) => item.name).join(', ') || 'Aplicar skills ao próximo pedido'}>
                    <span>{pending ? 'Carregando…' : label}</span>
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content className="cc-pop" side="top" align="start" sideOffset={8} aria-label="Skills do próximo pedido">
                    <div className="cc-pop-title">
                        <span>Skills do próximo pedido ({selected.length})</span>
                        <Popover.Close className="btn btn-secondary btn-sm">Pronto</Popover.Close>
                    </div>
                    {selected.length > 0 && (
                        <button type="button" className="cc-pop-item" disabled={pending} onClick={() => setSelected([])}>Limpar seleção</button>
                    )}
                    {error && <p role="alert">{error}</p>}
                    {loading ? <p role="status">Carregando…</p> : skills.map((skill) => {
                        const checked = selected.some((item) => item.id === skill.id);
                        return (
                            <label className="cc-pop-item check" data-disabled={pending || disabled} key={skill.id} data-active={checked ? '' : undefined}>
                                <input type="checkbox" checked={checked} disabled={pending || disabled} onChange={() => toggle(skill.id)} />
                                <span className="cc-pop-text">
                                    <span>{skill.name}</span>
                                    <span className="cc-pop-desc">{skill.description}</span>
                                </span>
                            </label>
                        );
                    })}
                    {!loading && !error && !skills.length && <a className="cc-pop-item" href={route('skills.index')}>Criar uma skill</a>}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
