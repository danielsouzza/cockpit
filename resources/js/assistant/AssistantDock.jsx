import TransferContext from '@/Components/chat/TransferContext';
import AgentPicker from '@/Components/chat/AgentPicker';
import { useAssistantChat } from './useAssistantChat';
import ChatView from '@/Components/chat/ChatView';
import { getJson, xsrfHeader } from '@/lib/http';
import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useDockSlot } from './dockSlot';
import { currentSpeechAnalyser, setBrowserVoice, speak, unlockAudio } from './speak';
import { lostDictationMessage, speechDecision, transientDictationError } from './voiceLogic';
import Turn, { BellIcon, SpeakerIcon, TasksMenu } from './Turn';
import { elapsed, LIVE, useAssistantTasks, useConversation, useNow } from './useConversation';
import { speechControls, useSpeech } from './useSpeech';
import { claudeDictationSupported, useClaudeDictation } from './useClaudeDictation';
import { speechInputSupported, useSpeechInput } from './useSpeechInput';
import TelegramControl from './TelegramControl';
import WhatsAppControl from './WhatsAppControl';

/**
 * Assistente de voz: segura Ctrl+Espaço (ou o microfone) e fala pro
 * assistente — uma sessão `claude` própria (no chat do Cockpit,
 * Components/chat) que repassa a instrução pro projeto certo (MCP
 * `projects`). Quem transcreve é o reconhecimento do Claude
 * (useClaudeDictation); sem ele, o do navegador. Quando ele responde
 * (hook Stop), esta aba fala a resposta. Desligado por padrão;
 * ligado/desligado fica no localStorage.
 *
 * Dois jeitos de falar: segurar (solta = envia) ou clicar no microfone
 * (ditado: grava sem segurar, com Cancelar e Enviar; Enter envia). Esc
 * cancela nos dois. Pausar/Retomar só na voz do navegador: o /voice em
 * tap não pausa — parar já transcreve. Também dá pra escrever no painel.
 *
 * Enquanto ele trabalha, o balão e o painel mostram o passo atual numa
 * linha ("ver mais" abre os passos, com o que ele escreveu e pensou) e
 * as tarefas que ele mandou pros projetos. A fala tem Pausar, Parar,
 * barra, "Ouvir de novo" e Mutar.
 */
const ENABLED_KEY = 'cockpit:assistant:enabled';
const SPOKEN_KEY = 'cockpit:assistant:spoken';
const MUTED_KEY = 'cockpit:assistant:muted';
// Nome antigo das chaves (antes de "assistant"): lido só como fallback.
const legacyKey = (key) => key.replace(':assistant:', ':jarvis:');

// Apertar e soltar mais rápido que isso no microfone = clique (ditado).
const CLICK_MS = 250;
// Balão some sozinho este tempo depois de tudo terminar (sem o mouse em cima).
const BUBBLE_MS = 20000;

const PHASE_LABEL = {
    idle: 'Pronto',
    listening: 'Ouvindo…',
    paused: 'Pausado',
    sending: 'Enviando…',
    thinking: 'Pensando…',
    preparing: 'Preparando voz…',
    speaking: 'Falando…',
    'speech-paused': 'Fala pausada',
};

function readFlag(key) {
    try {
        return (window.localStorage.getItem(key) ?? window.localStorage.getItem(legacyKey(key))) === '1';
    } catch {
        return false;
    }
}

function writeFlag(key, value) {
    try {
        window.localStorage.setItem(key, value ? '1' : '0');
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

export default function AssistantDock() {
    const slot = useDockSlot();
    const { assistant } = usePage().props;
    // Voz do navegador escolhida em Configurações (só vale com provedor "Navegador").
    useEffect(() => setBrowserVoice(assistant?.voice?.provider === 'browser' ? assistant.voice.voice : null), [assistant?.voice?.provider, assistant?.voice?.voice]);
    const name = assistant?.name ?? 'Assistente';

    const [enabled, setEnabled] = useState(() => readFlag(ENABLED_KEY));
    const [open, setOpen] = useState(false);
    const [session, setSession] = useState(null);
    const { configuration: chat, update: updateChat } = useAssistantChat(enabled && open);
    const chatDrafts = useRef(new Map());
    const [contextExcerpts, setContextExcerpts] = useState(null);
    const chatKey = `${chat.agent}:${chat.agent === 'codex' ? chat.account : ''}`;
    const selectChatAgent = (agent) => {
        setContextExcerpts(null);
        updateChat({ agent }).catch((failure) => setError(failure.message));
    };
    const contextTargets = chat.agents.filter((agent) => agent !== chat.agent);
    const chatAgentPicker = chat.agents.length > 1 || !chat.agents.includes(chat.agent)
        ? <AgentPicker current={chat.agent} agents={chat.agents} onChange={selectChatAgent} /> : null;
    const chatUrl = chat.agent === 'claude' ? session?.ws_url : chat.ws_url;
    const [error, setError] = useState(null);
    const [muted, setMuted] = useState(() => readFlag(MUTED_KEY));
    const mutedRef = useRef(muted);
    mutedRef.current = muted;

    const { turns, onEvent, resync, addPending, failPending } = useConversation();
    const { tasks, crons, refresh: refreshTasks, onProjectEvent, stopCron } = useAssistantTasks(enabled);
    const speech = useSpeech();

    let live = null;
    for (let i = turns.length - 1; i >= 0 && !live; i--) if (LIVE.includes(turns[i].status)) live = turns[i];
    const last = turns[turns.length - 1] ?? null;
    const now = useNow(Boolean(live) || tasks.length > 0);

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

    const sessionLost = useCallback(() => {
        setSession(null);
        setError('A sessão do assistente fechou.');
    }, []);

    // Balão: mostra o último turno até você fechar (X) ou ele sumir sozinho.
    // Turnos que já estavam no histórico ao abrir a página não abrem balão.
    const [dismissed, setDismissed] = useState(() => last?.id ?? null);
    const [hover, setHover] = useState(false);

    const send = useCallback(
        async (raw) => {
            const text = raw.trim();
            if (!text) return;
            setError(null);
            const id = addPending(text);
            try {
                await getJson(route('assistant.message'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                    body: JSON.stringify({ text }),
                });
            } catch (e) {
                failPending(id, e.message);
            }
        },
        [addPending, failPending],
    );

    const interrupt = useCallback(async () => {
        try {
            const result = await getJson(route('assistant.interrupt'), { method: 'POST', headers: xsrfHeader() });
            if (!result?.interrupted) setError('Não deu pra interromper: o terminal do assistente não respondeu.');
        } catch (e) {
            setError(e.message);
        }
    }, []);

    // Autoplay bloqueado (aba aberta sem clique): avisa em vez de sumir calado.
    const onBlocked = useCallback(() => setError('O navegador bloqueou o som desta aba. Clique na página e use "Ouvir de novo".'), []);
    const replay = useCallback((turn) => speak(turn.reply, { key: turn.doneKey, onBlocked }), [onBlocked]);

    // Mudo vale pra todas as abas (a outra aba falaria a resposta).
    useEffect(() => {
        const onStorage = (e) => e.key === MUTED_KEY && setMuted(readFlag(MUTED_KEY));
        window.addEventListener('storage', onStorage);
        return () => window.removeEventListener('storage', onStorage);
    }, []);

    const toggleMute = useCallback(() => {
        setMuted((m) => {
            writeFlag(MUTED_KEY, !m);
            if (!m) speechControls.stop(); // mutou falando: cala já
            return !m;
        });
    }, []);

    const browserSpeech = useSpeechInput({
        onFinal: send,
        // O que já tinha sido entendido aparece no erro, em vez de sumir.
        onError: (code, text) => setError(code === 'not-allowed' ? 'Permita o microfone no navegador.' : text ? lostDictationMessage(text) : `Microfone: ${code}`),
    });
    // Reconhecimento do Claude falhou (sem login válido, serviço fora):
    // cai pros outros até ligar de novo. Falha passageira (conexão caiu)
    // tenta de novo uma vez antes de trocar.
    const [claudeFailed, setClaudeFailed] = useState(false);
    const claudeErrors = useRef(0);
    const claudeOn = Boolean(session?.dictate_url) && claudeDictationSupported && !claudeFailed;
    const claude = useClaudeDictation({
        url: claudeOn ? session.dictate_url : null,
        onFinal: (text) => {
            claudeErrors.current = 0;
            send(text);
        },
        onError: (code, message, text) => {
            if (code === 'not-allowed') return setError('Permita o microfone no navegador.');
            if (transientDictationError(code) && ++claudeErrors.current < 2) return setError(lostDictationMessage(text));
            setClaudeFailed(true);
            setError(`Reconhecimento do Claude indisponível (${message}). ${speechInputSupported ? 'Usando o ditado do navegador.' : 'Este navegador não tem outro ditado; escreva no painel.'}${text ? ` Eu tinha entendido: «${text}».` : ''}`);
        },
    });
    const speechIn = claudeOn ? claude : browserSpeech;
    const voiceSupported = claudeOn || speechInputSupported;
    // O que o Claude está entendendo, ao vivo (o do navegador não aparece).
    const liveText = claudeOn && (claude.listening || claude.finalizing) ? claude.transcript : '';
    // Pausar só existe na voz do navegador.
    const canPause = Boolean(speechIn.pause);
    const micLevel = useMicLevel(speechIn.listening && !speechIn.paused);

    const stopListening = useCallback(() => speechIn.stop(), [speechIn]);

    // Ditado: começou com um clique no microfone, grava até Enviar/Cancelar.
    const [dictation, setDictation] = useState(false);
    const pressRef = useRef(null); // { at } enquanto o microfone está apertado

    const startListening = useCallback(() => {
        unlockAudio();
        speechControls.stop(); // falar por cima corta a fala dele (aqui ou em outra aba)
        setError(null);
        speechIn.start();
    }, [speechIn]);

    useEffect(() => {
        if (!speechIn.listening) setDictation(false);
    }, [speechIn.listening]);

    // Segurar Ctrl+Espaço = falar. Capture: o xterm não vê a tecla.
    const speechRef = useRef(speechIn);
    speechRef.current = speechIn;
    const stopRef = useRef(stopListening);
    stopRef.current = stopListening;
    const dictationRef = useRef(dictation);
    dictationRef.current = dictation;
    useEffect(() => {
        if (!enabled || !voiceSupported) return undefined;

        const onKeyDown = (e) => {
            const s = speechRef.current;
            if (e.code === 'Space' && e.ctrlKey) {
                e.preventDefault();
                e.stopPropagation();
                if (e.repeat) return;
                // No ditado, Ctrl+Espaço pausa/retoma (navegador) ou envia
                // (nativo); fora dele, segura pra falar.
                if (dictationRef.current) {
                    if (!s.pause) stopRef.current();
                    else (s.paused ? s.resume : s.pause)();
                } else if (!s.listening) startListening();
            } else if (e.key === 'Escape' && s.listening) {
                e.preventDefault();
                e.stopPropagation();
                s.cancel();
            } else if (e.key === 'Enter' && dictationRef.current && s.listening) {
                e.preventDefault();
                e.stopPropagation();
                stopRef.current();
            }
        };
        const onKeyUp = (e) => {
            if (!dictationRef.current && speechRef.current.listening && (e.code === 'Space' || e.key === 'Control')) {
                e.preventDefault();
                stopRef.current();
            }
        };
        // Segurando e trocou de janela: o soltar vai pra outra janela e o
        // microfone ficaria aberto. Sair da janela = soltar.
        const onBlur = () => {
            if (!dictationRef.current && speechRef.current.listening) stopRef.current();
        };

        window.addEventListener('keydown', onKeyDown, true);
        window.addEventListener('keyup', onKeyUp, true);
        window.addEventListener('blur', onBlur);
        return () => {
            window.removeEventListener('keydown', onKeyDown, true);
            window.removeEventListener('keyup', onKeyUp, true);
            window.removeEventListener('blur', onBlur);
        };
    }, [enabled, voiceSupported, startListening]);

    // Resposta que chegou com o microfone aberto: fala quando ele fechar
    // (falando junto, a voz dele entraria no seu ditado).
    const listeningRef = useRef(false);
    listeningRef.current = speechIn.listening;
    const deferredSpeech = useRef(null);
    useEffect(() => {
        const pending = deferredSpeech.current;
        if (speechIn.listening || !pending) return;
        deferredSpeech.current = null;
        if (!mutedRef.current && claimSpeech(pending.key)) speak(pending.text, { key: pending.key, onBlocked });
    }, [speechIn.listening, onBlocked]);

    // Eventos do terminal dele → conversa e fala; dos projetos → tarefas.
    useEffect(() => {
        if (!enabled || !window.Echo) return undefined;
        const channel = window.Echo.channel('projects');

        const onUpdated = (event) => {
            if (!event.is_assistant) return onProjectEvent(event);

            onEvent(event);
            if (event.hook_event === 'PostToolUse' || event.last_message) refreshTasks(600);
            if (!event.last_message) return;

            const s = event.agent_session ?? {};
            const key = `${s.id}:${s.finished_at}`;
            // Resposta a mensagem do WhatsApp/Telegram vai pra lá, não pro alto-falante.
            const decision = speechDecision({ summary: s.summary, muted: mutedRef.current, listening: listeningRef.current });
            if (decision === 'now' && claimSpeech(key)) speak(event.last_message, { key, onBlocked });
            else if (decision === 'later') deferredSpeech.current = { text: event.last_message, key };
        };

        channel.listen('.agent-session.updated', onUpdated);
        return () => channel.stopListening('.agent-session.updated', onUpdated);
    }, [enabled, onEvent, onProjectEvent, refreshTasks, onBlocked]);

    // O estado vem por push; um evento perdido (notebook dormiu, Wi-Fi,
    // reconexão) deixava o turno em "Pensando…". Confere o estado real ao
    // ligar, ao voltar pra aba e quando o WebSocket reconecta.
    useEffect(() => {
        if (!enabled) return undefined;
        const check = async () => {
            try {
                const state = await getJson(route('assistant.state'));
                if (state?.agent_session) resync(state.agent_session);
                refreshTasks();
            } catch {
                // sem rede: o próximo evento ou a próxima volta corrige
            }
        };
        const onVisible = () => document.visibilityState === 'visible' && check();
        const connection = window.Echo?.connector?.pusher?.connection;

        check();
        document.addEventListener('visibilitychange', onVisible);
        connection?.bind('connected', check);
        return () => {
            document.removeEventListener('visibilitychange', onVisible);
            connection?.unbind('connected', check);
        };
    }, [enabled, resync, refreshTasks]);

    const speaking = speech.status !== 'idle';
    const phase = speechIn.listening
        ? speechIn.paused
            ? 'paused'
            : 'listening'
        : speech.status === 'paused'
          ? 'speech-paused'
          : speaking
            ? speech.status === 'preparing'
                ? 'preparing'
                : 'speaking'
            : live?.status === 'sending' || (claudeOn && claude.finalizing)
              ? 'sending'
              : live
                ? 'thinking'
                : 'idle';
    const dotPhase = phase === 'preparing' ? 'thinking' : phase === 'speech-paused' ? 'paused' : phase;
    const phaseText = liveText
        ? liveText
        : speechIn.listening
          ? PHASE_LABEL[phase]
          : phase === 'thinking' && live?.status === 'working'
            ? `${live.activity ?? 'Pensando…'} · ${elapsed(live.startedAt, now)}`
            : PHASE_LABEL[phase];

    // Some sozinho depois que tudo acaba — não com o mouse em cima, nem com
    // resposta que chegou mutada (você ainda não leu).
    const bubbleTurn = last && last.id !== dismissed ? last : null;
    useEffect(() => {
        if (!bubbleTurn || live || speaking || hover || speechIn.listening) return undefined;
        if (muted && bubbleTurn.reply) return undefined;
        const timer = window.setTimeout(() => setDismissed(bubbleTurn.id), BUBBLE_MS);
        return () => window.clearTimeout(timer);
    }, [bubbleTurn, live, speaking, hover, muted, speechIn.listening]);


    const turnOn = () => {
        unlockAudio();
        setError(null);
        setClaudeFailed(false);
        writeFlag(ENABLED_KEY, true);
        setEnabled(true);
        setOpen(true);
    };


    // Esc dentro do balão/painel para a fala (fora deles o Esc é dos terminais).
    const onDockKey = (e) => {
        if (e.key === 'Escape' && speaking && !speechIn.listening) {
            e.preventDefault();
            speechControls.stop();
        }
    };

    const title = !enabled
        ? `Ligar o ${name} (assistente de voz)`
        : !voiceSupported
          ? `${name}: este navegador não tem reconhecimento de voz — use o Chrome ou o Edge`
          : dictation
            ? `${name}: clique pra enviar`
            : `${name}: clique pra ditar, segure pra falar (ou Ctrl+Espaço)`;

    // Botões do ditado (balão e cabeçalho do painel).
    const controls = speechIn.listening && dictation && (
        <span className="assistant-controls">
            {canPause && (
                <button type="button" className="assistant-head-btn" onClick={speechIn.paused ? speechIn.resume : speechIn.pause}>
                    {speechIn.paused ? 'Retomar' : 'Pausar'}
                </button>
            )}
            <button type="button" className="assistant-head-btn" onClick={speechIn.cancel}>Cancelar</button>
            <button type="button" className="assistant-head-btn assistant-send" onClick={stopListening}>Enviar</button>
        </span>
    );

    // Avisos dos projetos pro assistente (servidor, vale pra todas as abas).
    const [notices, setNotices] = useState(assistant?.project_notices !== false);
    const toggleNotices = async () => {
        const on = !notices;
        setNotices(on);
        try {
            await getJson(route('assistant.notices'), { method: 'POST', headers: { 'Content-Type': 'application/json', ...xsrfHeader() }, body: JSON.stringify({ on }) });
        } catch {
            setNotices(!on);
        }
    };
    const noticesButton = (
        <button
            type="button"
            className="assistant-icon-btn"
            data-active={notices ? undefined : ''}
            onClick={toggleNotices}
            title={notices ? 'Avisos dos projetos: ligados' : 'Avisos dos projetos: desligados'}
            aria-label={notices ? 'Desligar avisos dos projetos' : 'Ligar avisos dos projetos'}
            aria-pressed={!notices}
        >
            <BellIcon off={!notices} />
        </button>
    );

    const muteButton = (
        <button
            type="button"
            className="assistant-icon-btn"
            data-active={muted ? '' : undefined}
            onClick={toggleMute}
            title={muted ? 'Voz desligada: as respostas aparecem só em texto. Clique pra ligar.' : 'Mutar: respostas só em texto'}
            aria-label={muted ? 'Ligar a voz' : 'Mutar'}
            aria-pressed={muted}
        >
            <SpeakerIcon muted={muted} />
        </button>
    );

    const turnProps = { now, speech, controls: speechControls, onReplay: replay, onInterrupt: interrupt };
    const tasksLabel = tasks.length === 1 ? '1 tarefa em andamento' : `${tasks.length} tarefas em andamento`;

    // Montado uma vez (app.jsx); aparece no encaixe do topo da página atual.
    if (!slot) return null;

    return createPortal(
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
                    // No ditado, clicar de novo no microfone envia.
                    if (dictation) return stopListening();
                    pressRef.current = { at: Date.now() };
                    startListening();
                }}
                onPointerUp={() => {
                    const press = pressRef.current;
                    pressRef.current = null;
                    if (!press || !speechIn.listening) return;
                    // Clique rápido vira ditado (continua gravando); segurou = envia ao soltar.
                    if (Date.now() - press.at < CLICK_MS) setDictation(true);
                    else stopListening();
                }}
                onPointerLeave={() => {
                    // Segurando e arrastou pra fora: envia, como soltar. No ditado, nada.
                    if (pressRef.current && speechIn.listening) {
                        pressRef.current = null;
                        stopListening();
                    }
                }}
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
                <button type="button" className="topbar-icon-btn assistant-toggle" data-phase={dotPhase} title={open ? `Esconder o ${name}` : `Mostrar o ${name}`} onClick={() => setOpen((o) => !o)}>
                    <RobotIcon />
                    <span className="assistant-dot" data-phase={dotPhase} />
                </button>
            )}

            {enabled && !open && (error || speechIn.listening || liveText || bubbleTurn) && (
                <div className="assistant-bubble" role="status" onMouseEnter={() => setHover(true)} onMouseLeave={() => setHover(false)} onKeyDown={onDockKey}>
                    <div className="assistant-bubble-head">
                        <span className="assistant-dot" data-phase={dotPhase} />
                        <strong>{name}</strong>
                        <span className="assistant-phase">{phase === 'idle' ? '' : PHASE_LABEL[phase]}</span>
                        <span className="assistant-spacer" />
                        {noticesButton}
                        {muteButton}
                        <button type="button" className="assistant-icon-btn" onClick={() => setOpen(true)} title="Abrir a conversa" aria-label="Abrir a conversa">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden="true"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7" /></svg>
                        </button>
                        <button
                            type="button"
                            className="assistant-icon-btn"
                            onClick={() => {
                                setDismissed(last?.id ?? null);
                                setError(null);
                            }}
                            title="Fechar"
                            aria-label="Fechar"
                        >
                            ×
                        </button>
                    </div>
                    {error && <p className="assistant-error">{error}</p>}
                    {speechIn.listening || liveText ? (
                        <>
                            <p className="assistant-you">{liveText || PHASE_LABEL[phase]}</p>
                            {!speechIn.listening ? null : dictation ? (
                                <div className="assistant-bubble-actions">
                                    {controls}
                                    <span className="assistant-hint">Enter envia · Esc cancela</span>
                                </div>
                            ) : (
                                <p className="assistant-hint">Solte pra enviar · Esc cancela</p>
                            )}
                        </>
                    ) : (
                        bubbleTurn && <Turn key={bubbleTurn.id} turn={bubbleTurn} compact {...turnProps} />
                    )}
                    {tasks.length > 0 && (
                        <button type="button" className="assistant-link assistant-tasks-mini" onClick={() => setOpen(true)}>
                            <span className="assistant-spinner" /> {tasksLabel}
                        </button>
                    )}
                </div>
            )}

            {enabled && (
                <section className="assistant-panel" hidden={!open} aria-label={name} onKeyDown={onDockKey}>
                    <header className="assistant-panel-head">
                        <span className="assistant-dot" data-phase={dotPhase} />
                        <strong>{name}</strong>
                        <span className="assistant-phase">{phaseText}</span>
                        <TasksMenu tasks={tasks} crons={crons} onStopCron={stopCron} now={now} />
                        <span className="assistant-spacer" />
                        <TelegramControl active={open} />
                        <WhatsAppControl active={open} />
                        {controls}
                        {noticesButton}
                        {muteButton}
                        <button type="button" className="assistant-head-btn" onClick={() => setOpen(false)} title="Esconder">×</button>
                    </header>
                    {error && (
                        <p className="assistant-error assistant-panel-error">
                            {error} <button type="button" className="assistant-head-btn" onClick={session ? () => setError(null) : boot}>{session ? 'Ok' : 'Tentar de novo'}</button>
                        </p>
                    )}
                    <div className="assistant-stage">
                        {chatUrl ? (
                            <ChatView
                                key={chatUrl}
                                wsUrl={chatUrl}
                                agent={chat.agent}
                                account={chat.account}
                                dictateUrl={session?.dictate_url}
                                agentPicker={chatAgentPicker}
                                onContext={contextTargets.length ? setContextExcerpts : undefined}
                                codexAccounts={chat.accounts}
                                onCodexAccountChange={(account) => updateChat({ agent: 'codex', account }).catch((failure) => setError(failure.message))}
                                initialText={chatDrafts.current.get(chatKey)}
                                onDraftChange={(text) => {
                                    chatDrafts.current.set(chatKey, text);
                                }}
                                modelPreference={chat.model}
                                onModelChange={(model) => updateChat({ agent: chat.agent, model }).catch((failure) => {
                                    setError(failure.message);
                                    throw failure;
                                })}
                                onNotRunning={chat.agent === 'claude' ? sessionLost : undefined}
                                onExit={chat.agent === 'claude' ? sessionLost : undefined}
                            />
                        ) : chat.agent !== 'claude' && (
                            <div className="cc-empty">
                                Conecte uma conta em Configurações ou selecione outro agente.
                                {chatAgentPicker}
                            </div>
                        )}
                        {contextExcerpts && contextTargets.length > 0 && (
                            <TransferContext excerpts={contextExcerpts} source={chat.agent} agents={contextTargets}
                                onClose={() => setContextExcerpts(null)}
                                onTransfer={(destination, text) => {
                                    if (!text) return;
                                    const key = `${destination}:${destination === 'codex' ? chat.account : ''}`;
                                    chatDrafts.current.set(key, [chatDrafts.current.get(key), text].filter(Boolean).join('\n\n'));
                                    selectChatAgent(destination);
                                }} />
                        )}
                    </div>
                </section>
            )}
        </>,
        slot,
    );
}
