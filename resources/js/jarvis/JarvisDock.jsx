import Terminal from '@/Components/Terminal';
import { getJson, xsrfHeader } from '@/lib/http';
import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { setBrowserVoice, speak, stopSpeaking } from './speak';
import { speechInputSupported, useSpeechInput } from './useSpeechInput';

/**
 * Assistente de voz ("Jarvis"): segura Ctrl+Espaço (ou o microfone) e
 * fala; o texto vai pro terminal do assistente — uma sessão `claude`
 * própria que repassa a instrução pro projeto certo (MCP `projects`).
 * Quando ele responde (hook Stop), esta aba fala a resposta.
 * Desligado por padrão; ligado/desligado fica no localStorage.
 */
const ENABLED_KEY = 'cockpit:jarvis:enabled';
const SPOKEN_KEY = 'cockpit:jarvis:spoken';

const PHASE_LABEL = {
    idle: 'Pronto',
    listening: 'Ouvindo…',
    sending: 'Enviando…',
    thinking: 'Pensando…',
    speaking: 'Falando…',
};

function readEnabled() {
    try {
        return window.localStorage.getItem(ENABLED_KEY) === '1';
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
        setBubble({ you: text, reply: null });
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

    const speech = useSpeechInput({
        onFinal: send,
        onError: (code) => setError(code === 'not-allowed' ? 'Permita o microfone no navegador.' : `Microfone: ${code}`),
    });

    const startListening = useCallback(() => {
        stopSpeaking();
        setError(null);
        setPhase('listening');
        speech.start();
    }, [speech]);

    useEffect(() => {
        if (!speech.listening) setPhase((p) => (p === 'listening' ? 'idle' : p));
    }, [speech.listening]);

    // Segurar Ctrl+Espaço = falar. Capture: o xterm não vê a tecla.
    const speechRef = useRef(speech);
    speechRef.current = speech;
    useEffect(() => {
        if (!enabled || !speechInputSupported) return undefined;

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
    }, [enabled, startListening]);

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

            setBubble((b) => ({ you: b?.you ?? null, reply: event.last_message }));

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
        : speechInputSupported
          ? `${name}: segure pra falar (ou Ctrl+Espaço)`
          : `${name}: este navegador não tem reconhecimento de voz — use o Chrome ou o Edge`;

    return (
        <>
            <button
                type="button"
                className="topbar-icon-btn jarvis-mic"
                data-enabled={enabled ? '' : undefined}
                data-phase={phase}
                title={title}
                aria-label={title}
                onPointerDown={(e) => {
                    if (!enabled || !speechInputSupported || e.button !== 0) return;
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
                <MicIcon />
            </button>
            {enabled && (
                <button type="button" className="topbar-icon-btn jarvis-toggle" title={open ? `Esconder o ${name}` : `Mostrar o ${name}`} onClick={() => setOpen((o) => !o)}>
                    <span className="jarvis-dot" data-phase={phase} />
                </button>
            )}

            {enabled && (bubble || error || speech.listening) && !open && (
                <div className="jarvis-bubble" role="status">
                    {error && <p className="jarvis-error">{error}</p>}
                    {speech.listening && <p className="jarvis-you">{speech.transcript || 'Ouvindo…'}</p>}
                    {!speech.listening && bubble?.you && <p className="jarvis-you">{bubble.you}</p>}
                    {bubble?.reply && <p className="jarvis-reply"><b>{name}:</b> {bubble.reply}</p>}
                    {!bubble?.reply && !speech.listening && phase !== 'idle' && <p className="jarvis-phase">{PHASE_LABEL[phase]}</p>}
                </div>
            )}

            {enabled && (
                <section className="jarvis-panel" hidden={!open} aria-label={name}>
                    <header className="jarvis-panel-head">
                        <span className="jarvis-dot" data-phase={phase} />
                        <strong>{name}</strong>
                        <span className="jarvis-phase">{speech.listening ? speech.transcript || PHASE_LABEL.listening : PHASE_LABEL[phase]}</span>
                        <span className="jarvis-spacer" />
                        <kbd className="kbd" title="Segure pra falar">Ctrl Espaço</kbd>
                        <button type="button" className="jarvis-head-btn" onClick={turnOff} title={`Desligar o ${name}`}>Desligar</button>
                        <button type="button" className="jarvis-head-btn" onClick={() => setOpen(false)} title="Esconder">×</button>
                    </header>
                    {error && <p className="jarvis-error jarvis-panel-error">{error} <button type="button" className="jarvis-head-btn" onClick={boot}>Tentar de novo</button></p>}
                    <div className="jarvis-terminal">
                        {session?.ws_url && <Terminal key={session.ws_url} wsUrl={session.ws_url} onNotRunning={terminalLost} onExit={terminalLost} />}
                    </div>
                </section>
            )}
        </>
    );
}
