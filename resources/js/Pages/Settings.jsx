import Spinner from '@/Components/Spinner';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { getJson } from '@/lib/http';
import { speak, stopSpeaking } from '@/jarvis/speak';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const SAMPLE = 'Oi, eu sou o assistente do Cockpit. O projeto terminou e está pronto pra você revisar.';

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

function VoiceSection({ voice, providers }) {
    const { assistant } = usePage().props;
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({ provider: voice.provider, voice: voice.voice ?? '' });
    const browserVoices = useBrowserVoices();
    const [server, setServer] = useState({ loading: false, error: null, voices: [] });
    const [playing, setPlaying] = useState(false);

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

    const listen = async () => {
        setPlaying(true);
        await speak(SAMPLE, { provider: data.provider, voice: data.voice || null });
        setPlaying(false);
    };

    const submit = (e) => {
        e.preventDefault();
        put(route('settings.voice.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <div>
                <h2 className="card-title" style={{ margin: 0 }}>Sintetizador de voz</h2>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '13px' }}>Voz do {assistant?.name ?? 'assistente'}.</p>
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
                <label htmlFor="voice-select">Voz</label>
                {server.loading && data.provider !== 'browser' ? (
                    <div className="row muted" style={{ gap: '8px', fontSize: '13px' }}><Spinner /> Carregando vozes…</div>
                ) : (
                    <select id="voice-select" className="input" value={data.voice} onChange={(e) => setData('voice', e.target.value)}>
                        <option value="">Padrão</option>
                        {voices.map((v) => (
                            <option key={v.id} value={v.id}>
                                {v.name}{v.locale ? ` · ${v.locale}` : ''}{v.gender ? ` · ${v.gender}` : ''}{v.local ? ' · offline' : ''}
                            </option>
                        ))}
                    </select>
                )}
                {server.error && data.provider !== 'browser' && <p className="form-error">{server.error}</p>}
            </div>

            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="button" className="btn btn-secondary" onClick={playing ? () => { stopSpeaking(); setPlaying(false); } : listen}>
                    {playing ? 'Parar' : 'Ouvir'}
                </button>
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
                <VoiceSection voice={voice} providers={providers} />
            </div>
        </AuthenticatedLayout>
    );
}
