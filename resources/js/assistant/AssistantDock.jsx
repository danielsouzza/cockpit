import Terminal from '@/Components/Terminal';
import { getJson, xsrfHeader } from '@/lib/http';
import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { currentSpeechAnalyser, setBrowserVoice, speak, stopSpeaking, unlockAudio } from './speak';
import { speechInputSupported, useSpeechInput } from './useSpeechInput';
import { useNativeVoice } from './useNativeVoice';
import WhatsAppControl from './WhatsAppControl';

/**
 * Assistente de voz: segura Ctrl+Espaço (ou o microfone) e fala pro
 * terminal do assistente — uma sessão `claude` própria que repassa a
 * instrução pro projeto certo (MCP `projects`). Quem transcreve é o
 * ditado do próprio `claude` (useNativeVoice) quando o agent-runner tem
 * microfone; senão, o reconhecimento do navegador. Quando ele responde
 * (hook Stop), esta aba fala a resposta. Desligado por padrão;
 * ligado/desligado fica no localStorage.
 */
const ENABLED_KEY = 'cockpit:assistant:enabled';
const SPOKEN_KEY = 'cockpit:assistant:spoken';
const LEGACY_ENABLED_KEY = 'cockpit:jarvis:enabled';

const PHASE_LABEL = {
    idle: 'Pronto',
    listening: 'Ouvindo…',
    sending: 'Enviando…',
    thinking: 'Pensando…',
    speaking: 'Falando…',
};

function readEnabled() {
    try {
        const value = window.localStorage.getItem(ENABLED_KEY) ?? window.localStorage.getItem(LEGACY_ENABLED_KEY);
        return value === '1';
    } catch {
        return false;
    }
}

function writeEnabled(value) {
    try {
        window.localStorage.setItem(ENABLED_KEY, value ? '1' : '0');
    } catch {
        // storage bloqueado — vale só nesta página
    }
}

// Toda aba aberta recebe o mesmo broadcast: só a primeira fala.
function claimSpeech(key) {
    try {
        const last = JSON.parse(window.localStorage.getItem(SPOKEN_KEY) ?? 'null');
        if (last?.key === key) return false;
        window.localStorage.setItem(SPOKEN_KEY, JSON.stringify({ key, at: Date.now() }));
    } catch {
        // sem storage: fala mesmo assim
    }
    return true;
}

function MicIcon() {
    return (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="9" y="3" width="6" height="11" rx="3" />
            <path d="M5 11a7 7 0 0 0 14 0M12 18v3" />
        </svg>
    );
}

function RobotIcon() {
    return (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
            <path d="M12 3v3" />
            <circle cx="12" cy="2.6" r="0.9" fill="currentColor" stroke="none" />
            <rect x="4.5" y="6.5" width="15" height="12" rx="3.5" />
            <circle cx="9.3" cy="12" r="1.3" fill="currentColor" stroke="none" />
            <circle cx="14.7" cy="12" r="1.3" fill="currentColor" stroke="none" />
            <path d="M9.5 15.6h5M2.5 11v3M21.5 11v3" />
        </svg>
    );
}

// Peso de cada barra: o meio sobe mais, como um equalizador.
const BAR_WEIGHTS = [0.55, 1, 0.8, 0.45];

/**
 * Barrinhas que acompanham o volume: do microfone enquanto você fala,
 * da fala do assistente enquanto ele responde. Sem medida (voz do
 * navegador), animação simulada no CSS.
 */
function VoiceBars({ analyser }) {
    const ref = useRef(null);

    useEffect(() => {
        const bars = ref.current ? Array.from(ref.current.children) : [];
        if (!analyser || !bars.length) return undefined;
        const data = new Uint8Array(analyser.fftSize);
        let smooth = 0;
        let frame;
        const tick = () => {
            analyser.getByteTimeDomainData(data);
            let sum = 0;
            for (let i = 0; i < data.length; i++) {
                const v = (data[i] - 128) / 128;
                sum += v * v;
            }
            const level = Math.min(1, Math.sqrt(sum / data.length) * 4.5);
            smooth = smooth * 0.6 + level * 0.4;
            bars.forEach((bar, i) => {
                const jitter = 0.85 + Math.random() * 0.3;
                bar.style.transform = `scaleY(${Math.max(0.18, Math.min(1, smooth * BAR_WEIGHTS[i] * jitter * 1.6)).toFixed(3)})`;
            });
            frame = requestAnimationFrame(tick);
        };
        tick();
        return () => cancelAnimationFrame(frame);
    }, [analyser]);

    return (
        <span ref={ref} className="voice-bars" data-synthetic={analyser ? undefined : ''} aria-hidden="true">
            {BAR_WEIGHTS.map((_, i) => <span key={i} />)}
        </span>
    );
}

/** Microfone aberto em paralelo ao reconhecimento, só pra medir o volume. */
function useMicLevel(active) {
    const [analyser, setAnalyser] = useState(null);

    useEffect(() => {
        if (!active || !navigator.mediaDevices?.getUserMedia) return undefined;
        let stream;
        let cancelled = false;
        const ctx = unlockAudio();
        navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } }).then(
            (s) => {
                if (cancelled || !ctx) return s.getTracks().forEach((t) => t.stop());
                stream = s;
                const node = ctx.createAnalyser();
                node.fftSize = 512;
                ctx.createMediaStreamSource(s).connect(node);
                setAnalyser(node);
            },
            () => {},
        );
        return () => {
            cancelled = true;
            stream?.getTracks().forEach((t) => t.stop());
            setAnalyser(null);
        };
    }, [active]);

    return analyser;
}

export default function JarvisDock() {
    const { assistant } = usePage().props;
    // Voz do navegador escolhida em Configurações (só vale com provedor "Navegador").
    useEffect(() => setBrowserVoice(assistant?.voice?.provider === 'browser' ? assistant.voice.voice : null), [assistant?.voice?.provider, assistant?.voice?.voice]);
    const name = assistant?.name ?? 'Assistente';

    const [enabled, setEnabled] = useState(readEnabled);
    const [open, setOpen] = useState(false);
    const [session, setSession] = useState(null);
    const [phase, setPhase] = useState('idle');
    const [bubble, setBubble] = useState(null);
    const [error, setError] = useState(null);

    const boot = useCallback(async () => {
        setError(null);
        try {
            setSession(await getJson(route('assistant.start'), { method: 'POST', headers: xsrfHeader() }));
        } catch (e) {
            setError(e.message);
        }
    }, []);

    // Sobe o terminal do assistente ao ligar. Depois de um erro, só pelo
    // botão "Tentar de novo" — nada de loop de respawn.
    useEffect(() => {
        if (enabled && !session && !error) boot();
    }, [enabled, session, error, boot]);

    const terminalLost = useCallback(() => {
        setSession(null);
        setError('O terminal do assistente fechou.');
    }, []);

    const send = useCallback(async (text) => {
        setPhase('sending');
        try {
            await getJson(route('assistant.message'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ text }),
            });
            setPhase('thinking');
        } catch (e) {
            setError(e.message);
            setPhase('idle');
        }
    }, []);

    const browserSpeech = useSpeechInput({
        onFinal: send,
        onError: (code) => setError(code === 'not-allowed' ? 'Permita o microfone no navegador.' : `Microfone: ${code}`),
    });
    const native = useNativeVoice(session?.native_voice ? session.ws_url : null);
    const nativeOn = Boolean(session?.native_voice);
    const speech = nativeOn ? native : browserSpeech;
    const voiceSupported = nativeOn || speechInputSupported;

    const micLevel = useMicLevel(speech.listening);

    const startListening = useCallback(() => {
        unlockAudio();
        stopSpeaking();
        setError(null);
        setPhase('listening');
        speech.start();
    }, [speech]);

    // Soltou: no nativo o claude transcreve e envia ("enviando"); no
    // navegador o send() já cuida da fase.
    const wasListening = useRef(false);
    useEffect(() => {
        if (speech.listening) {
            wasListening.current = true;
            return;
        }
        if (!wasListening.current) return;
        wasListening.current = false;
        setPhase((p) => (p === 'listening' ? (nativeOn ? 'sending' : 'idle') : p));
    }, [speech.listening, nativeOn]);

    // Nada começou (fala vazia, cancelou): volta pro pronto.
    useEffect(() => {
        if (phase !== 'sending' || !nativeOn) return undefined;
        const timer = window.setTimeout(() => setPhase((p) => (p === 'sending' ? 'idle' : p)), 15000);
        return () => window.clearTimeout(timer);
    }, [phase, nativeOn]);

    // Segurar Ctrl+Espaço = falar. Capture: o xterm não vê a tecla.
    const speechRef = useRef(speech);
    speechRef.current = speech;
    useEffect(() => {
        if (!enabled || !voiceSupported) return undefined;

        const onKeyDown = (e) => {
            if (e.code === 'Space' && e.ctrlKey) {
                e.preventDefault();
                e.stopPropagation();
                if (!e.repeat && !speechRef.current.listening) startListening();
            } else if (e.key === 'Escape' && speechRef.current.listening) {
                speechRef.current.cancel();
            }
        };
        const onKeyUp = (e) => {
            if (speechRef.current.listening && (e.code === 'Space' || e.key === 'Control')) {
                e.preventDefault();
                speechRef.current.stop();
            }
        };

        window.addEventListener('keydown', onKeyDown, true);
        window.addEventListener('keyup', onKeyUp, true);
        return () => {
            window.removeEventListener('keydown', onKeyDown, true);
            window.removeEventListener('keyup', onKeyUp, true);
        };
    }, [enabled, voiceSupported, startListening]);

    // Respostas do assistente → voz.
    useEffect(() => {
        if (!enabled || !window.Echo) return undefined;
        const channel = window.Echo.channel('projects');

        const onUpdated = (event) => {
            if (!event.is_assistant) return;
            const s = event.agent_session ?? {};

            if (s.status === 'running') {
                setPhase((p) => (p === 'speaking' || p === 'listening' ? p : 'thinking'));
                return;
            }

            if (!event.last_message) return;

            setBubble({ reply: event.last_message });

            if (!claimSpeech(`${s.id}:${s.finished_at}`)) {
                setPhase('idle');
                return;
            }

            speak(event.last_message, { onStart: () => setPhase('speaking') }).finally(() =>
                setPhase((p) => (p === 'speaking' || p === 'thinking' ? 'idle' : p)),
            );
        };

        channel.listen('.agent-session.updated', onUpdated);
        return () => channel.stopListening('.agent-session.updated', onUpdated);
    }, [enabled]);

    // Balão some sozinho um tempo depois de tudo terminar.
    useEffect(() => {
        if (phase !== 'idle' || !bubble) return undefined;
        const timer = window.setTimeout(() => setBubble(null), 12000);
        return () => window.clearTimeout(timer);
    }, [phase, bubble]);

    const turnOn = () => {
        unlockAudio();
        setError(null);
        writeEnabled(true);
        setEnabled(true);
        setOpen(true);
    };

    const turnOff = () => {
        speech.cancel();
        stopSpeaking();
        writeEnabled(false);
        setEnabled(false);
        setOpen(false);
        setBubble(null);
        setPhase('idle');
    };

    const title = !enabled
        ? `Ligar o ${name} (assistente de voz)`
        : voiceSupported
          ? `${name}: segure pra falar (ou Ctrl+Espaço)`
          : `${name}: sem reconhecimento de voz neste navegador`;

    return (
        <>
            <button
                type="button"
                className="topbar-icon-btn assistant-mic"
                data-enabled={enabled ? '' : undefined}
                data-phase={phase}
                title={title}
                aria-label={title}
                onPointerDown={(e) => {
                    if (!enabled || !voiceSupported || e.button !== 0) return;
                    e.preventDefault();
                    startListening();
                }}
                onPointerUp={() => speech.listening && speech.stop()}
                onPointerLeave={() => speech.listening && speech.stop()}
                onClick={() => !enabled && turnOn()}
                onContextMenu={(e) => {
                    if (!enabled) return;
                    e.preventDefault();
                    setOpen((o) => !o);
                }}
            >
                {phase === 'listening' ? <VoiceBars analyser={micLevel} /> : phase === 'speaking' ? <VoiceBars analyser={currentSpeechAnalyser()} /> : <MicIcon />}
            </button>
            {enabled && (
                <button type="button" className="topbar-icon-btn assistant-toggle" data-phase={phase} title={open ? `Esconder o ${name}` : `Mostrar o ${name}`} onClick={() => setOpen((o) => !o)}>
                    <RobotIcon />
                    <span className="assistant-dot" data-phase={phase} />
                </button>
            )}

            {enabled && (bubble?.reply || error) && !open && (
                <div className="assistant-bubble" role="status">
                    {error && <p className="assistant-error">{error}</p>}
                    {bubble?.reply && <p className="assistant-reply"><b>{name}:</b> {bubble.reply}</p>}
                </div>
            )}

            {enabled && (
                <section className="assistant-panel" hidden={!open} aria-label={name}>
                    <header className="assistant-panel-head">
                        <span className="assistant-dot" data-phase={phase} />
                        <strong>{name}</strong>
                        <span className="assistant-phase">{PHASE_LABEL[phase]}</span>
                        <span className="assistant-spacer" />
                        <WhatsAppControl />
                        <kbd className="kbd" title="Segure pra falar">Ctrl Espaço</kbd>
                        <button type="button" className="assistant-head-btn" onClick={turnOff} title={`Desligar o ${name}`}>Desligar</button>
                        <button type="button" className="assistant-head-btn" onClick={() => setOpen(false)} title="Esconder">×</button>
                    </header>
                    {error && <p className="assistant-error assistant-panel-error">{error} <button type="button" className="assistant-head-btn" onClick={boot}>Tentar de novo</button></p>}
                    <div className="assistant-terminal">
                        {session?.ws_url && <Terminal key={session.ws_url} wsUrl={session.ws_url} onNotRunning={terminalLost} onExit={terminalLost} />}
                    </div>
                </section>
            )}
        </>
    );
}
