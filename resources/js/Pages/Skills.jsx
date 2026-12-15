import Dialog from '@/Components/ui/Dialog';
import { readSkillJson } from '@/Components/chat/SkillPicker';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { importSkill } from './githubSkill.js';

const instructionLimit = 100_000;

function SkillImport({ onClose, onLoaded }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [controller] = useState(() => new AbortController());

    const close = () => {
        controller.abort();
        onClose();
    };

    async function submit(event) {
        event.preventDefault();
        setBusy(true);
        setError('');
        try {
            const draft = await importSkill(event.currentTarget.elements.url.value, controller.signal);
            if (!controller.signal.aborted) onLoaded(draft);
        } catch (failure) {
            setError(failure.message);
            setBusy(false);
        }
    }

    return (
        <Dialog title="Importar do GitHub" onClose={close} className="skill-dialog">
            <form className="skills-editor" onSubmit={submit}>
                <label className="field">
                    Link público do GitHub
                    <input className="input" type="url" name="url" placeholder="https://github.com/autor/repo/tree/main/skills/exemplo" autoFocus required disabled={busy} />
                </label>
                <p className="dialog-body">Cole o link do SKILL.md ou da pasta que contém o arquivo. Apenas o texto será importado.</p>
                {error && <p role="alert">{error}</p>}
                <div className="dialog-actions">
                    <button type="button" className="btn btn-secondary" onClick={close}>Cancelar</button>
                    <button className="btn btn-primary" disabled={busy}>{busy ? 'Buscando…' : 'Importar'}</button>
                </div>
            </form>
        </Dialog>
    );
}

function SkillEditor({ skill, draft, onClose }) {
    const { data, setData, post, put, errors, processing } = useForm(draft ?? {
        name: skill?.name ?? '',
        description: skill?.description ?? '',
        instructions: skill?.instructions ?? '',
    });

    const tooLong = data.name.length > 100 || data.description.length > 240 || data.instructions.length > instructionLimit;

    const submit = (event) => {
        event.preventDefault();
        const options = { onSuccess: onClose, preserveScroll: true };
        if (skill) put(route('skills.update', skill.id), options);
        else post(route('skills.store'), options);
    };

    return (
        <Dialog className="skill-dialog" title={skill ? 'Editar skill' : draft ? 'Revisar skill importada' : 'Nova skill'} onClose={onClose}>
            <form onSubmit={submit} className="skills-editor">
                {draft && <p className="dialog-body">Confira as instruções antes de salvar. Scripts e arquivos auxiliares não foram incluídos.</p>}
                <label className="field">
                    Nome
                    <input className="input" autoFocus placeholder="Ex. Revisão de código" value={data.name} onChange={(event) => setData('name', event.target.value)} maxLength={100} required />
                    {data.name.length > 100 && <span role="alert">Reduza o nome para 100 caracteres.</span>}
                    {errors.name && <span role="alert">{errors.name}</span>}
                </label>
                <label className="field">
                    Descrição
                    <input className="input" placeholder="Quando usar esta skill?" value={data.description} onChange={(event) => setData('description', event.target.value)} maxLength={240} required />
                    {data.description.length > 240 && <span role="alert">Reduza a descrição para 240 caracteres.</span>}
                    {errors.description && <span role="alert">{errors.description}</span>}
                </label>
                <label className="field">
                    Instruções em Markdown
                    <textarea className="input" placeholder="Descreva as etapas que o agente deve seguir…" value={data.instructions} onChange={(event) => setData('instructions', event.target.value)} rows={9} maxLength={instructionLimit} required />
                    <small>{data.instructions.length} / {instructionLimit.toLocaleString('pt-BR')}</small>
                    {data.instructions.length > instructionLimit && <span role="alert">Reduza as instruções para {instructionLimit.toLocaleString('pt-BR')} caracteres.</span>}
                    {errors.instructions && <span role="alert">{errors.instructions}</span>}
                </label>
                <div className="dialog-actions">
                    <button type="button" className="btn btn-secondary" onClick={onClose}>Cancelar</button>
                    <button type="submit" className="btn btn-primary" disabled={processing || tooLong}>Salvar</button>
                </div>
            </form>
        </Dialog>
    );
}

function DeleteSkill({ skill, onClose }) {
    const { delete: destroy, processing } = useForm();
    return (
        <Dialog title="Excluir skill" onClose={onClose}>
            <p className="dialog-body">Excluir a skill “{skill.name}” do catálogo?</p>
            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose}>Cancelar</button>
                <button type="button" className="btn btn-primary" disabled={processing} onClick={() => destroy(route('skills.destroy', skill.id), { onSuccess: onClose, preserveScroll: true })}>Excluir</button>
            </div>
        </Dialog>
    );
}

export default function Skills({ skills }) {
    const [editor, setEditor] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const edit = async (id) => {
        setLoading(true);
        setError('');
        try {
            setEditor({ skill: await readSkillJson(route('skills.show', id)) });
        } catch (failure) {
            setError(failure.message);
        } finally {
            setLoading(false);
        }
    };

    return (
        <AuthenticatedLayout>
            <Head title="Skills" />
            <div className="page page-narrow">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Skills</h1>
                        <p className="page-subtitle">Salve instruções reutilizáveis e selecione uma ou mais skills no chat antes de enviar o pedido.</p>
                    </div>
                    <div className="skills-actions">
                        <button type="button" className="btn btn-secondary" disabled={loading} onClick={() => setEditor({ importing: true })}>Importar do GitHub</button>
                        <button type="button" className="btn btn-primary" disabled={loading} onClick={() => setEditor({})}>Nova skill</button>
                    </div>
                </header>
                {error && <p role="alert">{error}</p>}
                {!skills.length && <p>Crie uma skill para ela aparecer no seletor do chat.</p>}
                <ul className="skills-list">
                    {skills.map((skill) => (
                        <li key={skill.id}>
                            <div>
                                <h2>{skill.name}</h2>
                                <p>{skill.description}</p>
                            </div>
                            <div className="skills-actions">
                                <button type="button" className="btn btn-secondary btn-sm" disabled={loading} onClick={() => edit(skill.id)}>Editar</button>
                                <button type="button" className="btn btn-secondary btn-sm" disabled={loading} onClick={() => setDeleting(skill)}>Excluir</button>
                            </div>
                        </li>
                    ))}
                </ul>
            </div>
            {editor?.importing && <SkillImport onClose={() => setEditor(null)} onLoaded={(draft) => setEditor({ draft })} />}
            {editor && !editor.importing && <SkillEditor draft={editor.draft} skill={editor.skill} onClose={() => setEditor(null)} />}
            {deleting && <DeleteSkill skill={deleting} onClose={() => setDeleting(null)} />}
        </AuthenticatedLayout>
    );
}
