import Spinner from '@/Components/Spinner';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { getJson } from '@/lib/http';
import { speak, stopSpeaking } from '@/jarvis/speak';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const SAMPLE = 'Oi, eu sou o assistente do Cockpit. O projeto terminou e está pronto pra você revisar.';

const GENDER = { female: 'Feminina', male: 'Masculina' };

// "Microsoft Francisca Online (Natural) - Portuguese (Brazil)" → Francisca + Natural.
function describeVoice(v) {
    const natural = /\(natural\)|neural/i.test(`${v.name} ${v.id}`);
    const name = v.name
        .replace(/^(Microsoft|Google)\s+/i, '')
        .replace(/\s+Online/i, '')
        .replace(/\s*\(Natural\)/i, '')
        .replace(/\s+-\s+.*$/, '')
        .trim() || v.name;
    const tags = [v.locale, GENDER[String(v.gender ?? '').toLowerCase()], natural && 'Natural', v.local && 'Offline'].filter(Boolean);
    return { name, tags };
}

function PlayIcon({ playing }) {
    return playing ? (
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2" /></svg>
    ) : (
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5Z" /></svg>
    );
}

function VoiceList({ voices, value, onChange, playingId, onPlay }) {
    const rows = [{ id: '', name: 'Padrão', tags: [] }, ...voices.map((v) => ({ id: v.id, ...describeVoice(v) }))];

    return (
        <div className="voice-list" role="radiogroup" aria-label="Voz">
            {rows.map((row) => (
                <div key={row.id || 'default'} className="voice-row" data-selected={value === row.id ? '' : undefined}>
                    <button type="button" role="radio" aria-checked={value === row.id} className="voice-pick" onClick={() => onChange(row.id)}>
                        <span className="voice-radio" />
                        <span className="voice-name">{row.name}</span>
                        <span className="voice-tags">{row.tags.map((t) => <span key={t} className="voice-tag">{t}</span>)}</span>
                    </button>
                    <button
                        type="button" className="voice-play" onClick={() => onPlay(row.id)}
                        title={playingId === row.id ? 'Parar' : `Ouvir ${row.name}`} aria-label={playingId === row.id ? 'Parar' : `Ouvir ${row.name}`}
                    >
                        <PlayIcon playing={playingId === row.id} />
                    </button>
                </div>
            ))}
        </div>
    );
}

// Vozes do navegador (carregam assíncronas no Chrome: evento voiceschanged).
function useBrowserVoices() {
    const [voices, setVoices] = useState([]);

    useEffect(() => {
        if (!window.speechSynthesis) return undefined;
        const load = () => setVoices(
            window.speechSynthesis.getVoices()
                .filter((v) => v.lang?.toLowerCase().startsWith('pt'))
                .map((v) => ({ id: v.name, name: v.name, locale: v.lang, gender: null, local: v.localService })),
        );
        load();
        window.speechSynthesis.addEventListener('voiceschanged', load);
        return () => window.speechSynthesis.removeEventListener('voiceschanged', load);
    }, []);

    return voices;
}

function AssistantSection() {
    const { assistant } = usePage().props;
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({ name: assistant?.name ?? '' });

    const submit = (e) => {
        e.preventDefault();
        put(route('settings.assistant.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <h2 className="card-title" style={{ margin: 0 }}>Assistente</h2>
            <div className="field">
                <label htmlFor="assistant-name">Nome</label>
                <input
                    id="assistant-name" className="input" maxLength={30} value={data.name}
                    placeholder="Assistente" onChange={(e) => setData('name', e.target.value)}
                />
                {errors.name && <p className="form-error">{errors.name}</p>}
            </div>
            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="submit" className="btn btn-primary" disabled={processing || !data.name.trim() || data.name.trim() === assistant?.name}>
                    {processing ? <Spinner /> : 'Salvar'}
                </button>
            </div>
        </form>
    );
}

function VoiceSection({ voice, providers }) {
    const { assistant } = usePage().props;
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({ provider: voice.provider, voice: voice.voice ?? '' });
    const browserVoices = useBrowserVoices();
    const [server, setServer] = useState({ loading: false, error: null, voices: [] });
    // id da voz tocando agora ('' = Padrão, null = nada).
    const [playingId, setPlayingId] = useState(null);

    useEffect(() => {
        if (data.provider === 'browser') return undefined;
        const controller = new AbortController();
        setServer({ loading: true, error: null, voices: [] });
        getJson(route('settings.voices', { provider: data.provider }), { signal: controller.signal })
            .then((res) => setServer({ loading: false, error: null, voices: res.voices }))
            .catch((e) => { if (!controller.signal.aborted) setServer({ loading: false, error: e.message, voices: [] }); });
        return () => controller.abort();
    }, [data.provider]);

    useEffect(() => () => stopSpeaking(), []);

    const voices = data.provider === 'browser' ? browserVoices : server.voices;

    const pickProvider = (id) => setData((d) => ({ ...d, provider: id, voice: id === voice.provider ? voice.voice ?? '' : '' }));

    const play = async (id) => {
        if (playingId === id) {
            stopSpeaking();
            setPlayingId(null);
            return;
        }
        setPlayingId(id);
        await speak(SAMPLE, { provider: data.provider, voice: id || null });
        setPlayingId((current) => (current === id ? null : current));
    };

    const submit = (e) => {
        e.preventDefault();
        put(route('settings.voice.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <div>
                <h2 className="card-title" style={{ margin: 0 }}>Sintetizador de voz</h2>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '13px' }}>Voz do {assistant?.name || 'assistente'}.</p>
            </div>

            <div className="field">
                <label>Provedor</label>
                <div className="segmented" style={{ alignSelf: 'flex-start' }}>
                    {providers.map((p) => (
                        <button
                            key={p.id} type="button" className="segmented-item"
                            data-active={data.provider === p.id} disabled={!p.available}
                            title={p.available ? p.label : `${p.label}: conecte em Integrações`}
                            onClick={() => pickProvider(p.id)}
                        >
                            {p.label}
                        </button>
                    ))}
                </div>
                {providers.some((p) => !p.available) && (
                    <p className="form-hint" style={{ margin: '6px 0 0' }}>
                        <Link href={route('integrations.index')}>Conectar ElevenLabs ou Azure</Link>
                    </p>
                )}
                {errors.provider && <p className="form-error">{errors.provider}</p>}
            </div>

            <div className="field">
                <label>Voz</label>
                {server.loading && data.provider !== 'browser' ? (
                    <div className="row muted" style={{ gap: '8px', fontSize: '13px' }}><Spinner /> Carregando vozes…</div>
                ) : (
                    <VoiceList voices={voices} value={data.voice} onChange={(id) => setData('voice', id)} playingId={playingId} onPlay={play} />
                )}
                {server.error && data.provider !== 'browser' && <p className="form-error">{server.error}</p>}
            </div>

            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="submit" className="btn btn-primary" disabled={processing}>{processing ? <Spinner /> : 'Salvar'}</button>
            </div>
        </form>
    );
}

export default function Settings({ voice, providers }) {
    return (
        <AuthenticatedLayout>
            <Head title="Configurações" />
            <div className="page page-narrow">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Configurações</h1>
                    </div>
                </header>
                <div className="stack" style={{ gap: '16px' }}>
                    <AssistantSection />
                    <VoiceSection voice={voice} providers={providers} />
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
