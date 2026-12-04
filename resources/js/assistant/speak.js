// Texto → voz. Pede o áudio ao Laravel (ElevenLabs/Azure, chave fica no
// servidor); 204 = sem provedor configurado → voz do navegador.
//
// Uma fala por vez, com controle: pausar/retomar, parar, avançar (só no
// áudio do provedor) e um estado que a tela assina (subscribeSpeech).
import { xsrfHeader } from '@/lib/http';
import { speechChunks } from './voiceLogic';

// Voz do navegador escolhida em Configurações (prop compartilhada `assistant.voice`).
let browserVoice = null;
export function setBrowserVoice(name) {
    browserVoice = name || null;
}

/**
 * status: idle | preparing (buscando o áudio) | speaking | paused.
 * key: quem pediu a fala (a resposta do turno), pra tela saber de quem são
 * os controles. progress: 0..1. canSeek: dá pra clicar na barra.
 */
export const SPEECH_IDLE = Object.freeze({ status: 'idle', key: null, progress: 0, canSeek: false });
let state = SPEECH_IDLE;
const listeners = new Set();

function setState(patch) {
    state = patch === SPEECH_IDLE ? SPEECH_IDLE : { ...state, ...patch };
    listeners.forEach((fn) => fn(state));
}

export function getSpeechState() {
    return state;
}

export function subscribeSpeech(fn) {
    listeners.add(fn);
    return () => listeners.delete(fn);
}

let generation = 0;
let current = null; // { audio } (provedor) ou { browser: true }
let finish = null; // resolve o speak() em andamento

// Último MP3 da voz salva: "Ouvir de novo" a mesma resposta não gasta cota.
const cache = { text: null, url: null };

// Volume da fala pra animação do botão (AssistantDock). Só com áudio do
// servidor (ElevenLabs/Azure): a voz do navegador não expõe o som, aí a
// animação é simulada. O AudioContext precisa nascer num gesto do usuário
// (ligar, apertar pra falar): criado fora disso ele fica mudo e levaria o
// áudio junto — nesse caso o áudio toca direto, sem medir.
let audioContext = null;
let speechAnalyser = null;

export function unlockAudio() {
    const Ctx = window.AudioContext ?? window.webkitAudioContext;
    if (!Ctx) return null;
    audioContext ??= new Ctx();
    if (audioContext.state === 'suspended') audioContext.resume().catch(() => {});
    return audioContext;
}

export function audioContextReady() {
    return audioContext?.state === 'running' ? audioContext : null;
}

/** Analyser da fala tocando agora (null = sem medida). */
export function currentSpeechAnalyser() {
    return speechAnalyser;
}

/** Tira o que não faz sentido em voz alta: código, markdown, links, caminhos. */
export function cleanForSpeech(text) {
    return String(text ?? '')
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/`([^`]*)`/g, '$1')
        .replace(/https?:\/\/\S+/g, ' ')
        .replace(/(?:^|\s)[~.]?\/[\w./-]+/g, ' ')
        .replace(/[*_#>|]+/g, ' ')
        .replace(/^\s*[-•]\s+/gm, '')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 1500);
}

export function stopSpeaking() {
    generation += 1;
    current?.audio?.pause();
    if (current?.browser || window.speechSynthesis?.speaking) window.speechSynthesis?.cancel();
    current = null;
    speechAnalyser = null;
    const done = finish;
    finish = null;
    done?.();
    if (state !== SPEECH_IDLE) setState(SPEECH_IDLE);
}

export function pauseSpeaking() {
    if (state.status !== 'speaking' || !current) return;
    if (current.audio) current.audio.pause();
    else window.speechSynthesis?.pause();
    setState({ status: 'paused' });
}

export function resumeSpeaking() {
    if (state.status !== 'paused' || !current) return;
    if (current.audio) current.audio.play().catch(stopSpeaking);
    else window.speechSynthesis?.resume();
    setState({ status: 'speaking' });
}

/** fraction 0..1 — só no áudio do provedor (a voz do navegador não deixa). */
export function seekSpeaking(fraction) {
    const audio = current?.audio;
    if (!audio || !Number.isFinite(audio.duration)) return;
    audio.currentTime = Math.max(0, Math.min(1, fraction)) * audio.duration;
    setState({ progress: audio.currentTime / audio.duration });
}

/** URL do MP3, ou null = voz do navegador. `own`: a URL é só desta fala. */
async function fetchAudio(clean, provider, voice) {
    const preview = Boolean(provider || voice);
    if (!preview && cache.text === clean && cache.url) return { url: cache.url, own: false };

    const response = await fetch(route('assistant.speech'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'audio/mpeg', ...xsrfHeader() },
        // provider/voice: só a prévia de Configurações manda; o resto usa o salvo.
        body: JSON.stringify({ text: clean, provider, voice }),
    });
    if (response.status !== 200) return null;

    const url = URL.createObjectURL(await response.blob());
    if (preview) return { url, own: true };

    if (cache.url) URL.revokeObjectURL(cache.url);
    cache.text = clean;
    cache.url = url;
    return { url, own: false };
}

function playAudio(url, mine, onStart, done, onBlocked) {
    const audio = new Audio(url);
    current = { audio };
    const mineNow = () => mine === generation;
    const ctx = audioContextReady();
    if (ctx) {
        try {
            const analyser = ctx.createAnalyser();
            analyser.fftSize = 512;
            ctx.createMediaElementSource(audio).connect(analyser);
            analyser.connect(ctx.destination);
            speechAnalyser = analyser;
        } catch {
            speechAnalyser = null;
        }
    }

    audio.onloadedmetadata = () => mineNow() && setState({ canSeek: Number.isFinite(audio.duration) });
    audio.ontimeupdate = () => mineNow() && audio.duration && setState({ progress: audio.currentTime / audio.duration });
    audio.onended = done;
    audio.onerror = done;
    audio
        .play()
        .then(() => {
            if (!mineNow()) return;
            setState({ status: 'speaking' });
            onStart?.();
        })
        .catch((err) => {
            // Aba sem clique desde que abriu: o navegador não deixa tocar.
            if (err?.name === 'NotAllowedError') onBlocked?.();
            done();
        });
}

/** Vozes do navegador: na primeira fala a lista ainda vem vazia (chega no voiceschanged). */
function browserVoices() {
    const voices = window.speechSynthesis.getVoices();
    if (voices.length) return Promise.resolve(voices);
    return new Promise((resolve) => {
        const timer = window.setTimeout(() => resolve(window.speechSynthesis.getVoices()), 1000);
        window.speechSynthesis.addEventListener('voiceschanged', () => {
            window.clearTimeout(timer);
            resolve(window.speechSynthesis.getVoices());
        }, { once: true });
    });
}

/**
 * Voz do navegador, uma frase por vez: fala longa de uma vez o Chrome corta
 * (~15 s) sem disparar o fim, e o dock ficava em "Falando…". Cada frase tem
 * um vigia: passou bem do tempo esperado sem terminar, segue pra próxima.
 */
async function playBrowser(text, voiceName, mine, onStart, done) {
    if (!window.speechSynthesis) return done();

    const voices = await browserVoices();
    if (mine !== generation) return done();
    // Voz escolhida em Configurações; senão a primeira pt-BR.
    const voice = (voiceName && voices.find((v) => v.name === voiceName)) || voices.find((v) => v.lang?.toLowerCase().startsWith('pt-br'));

    const chunks = speechChunks(text);
    let spoken = 0;
    current = { browser: true };

    const next = (index) => {
        if (mine !== generation) return;
        if (index >= chunks.length) return done();

        const chunk = chunks[index];
        const utterance = new SpeechSynthesisUtterance(chunk);
        utterance.lang = 'pt-BR';
        if (voice) utterance.voice = voice;

        let finished = false;
        let watchdog = null;
        const arm = () => {
            watchdog = window.setTimeout(() => {
                if (finished || mine !== generation) return;
                // Pausado pelo usuário: espera, não pula a frase.
                if (state.status === 'paused') return arm();
                finished = true;
                window.speechSynthesis.cancel();
                spoken += chunk.length + 1;
                next(index + 1);
            }, 4000 + chunk.length * 120);
        };
        arm();
        const advance = () => {
            if (finished) return;
            finished = true;
            window.clearTimeout(watchdog);
            spoken += chunk.length + 1;
            next(index + 1);
        };

        utterance.onstart = () => {
            if (mine !== generation || index > 0) return;
            setState({ status: 'speaking' });
            onStart?.();
        };
        // Sem barra clicável, mas dá pra mostrar até onde já falou.
        utterance.onboundary = (e) => mine === generation && setState({ progress: Math.min(1, (spoken + e.charIndex) / text.length) });
        utterance.onend = advance;
        utterance.onerror = advance;
        window.speechSynthesis.speak(utterance);
    };

    next(0);
}

/**
 * Fala `text`, interrompendo o que estiver tocando. Resolve quando termina,
 * dá erro ou outra fala/stopSpeaking() a interrompe. Pausar não resolve.
 * `key`: identifica a fala no estado (os controles da resposta certa).
 */
export async function speak(text, { key = null, onStart, provider, voice, onBlocked } = {}) {
    const clean = cleanForSpeech(text);
    if (!clean) return;

    stopSpeaking();
    const mine = generation;
    setState({ status: 'preparing', key, progress: 0, canSeek: false });

    let audio = null;
    try {
        audio = await fetchAudio(clean, provider, voice);
    } catch {
        // rede/servidor: cai pra voz do navegador
    }

    if (mine !== generation) {
        if (audio?.own) URL.revokeObjectURL(audio.url);
        return;
    }

    await new Promise((resolve) => {
        const done = () => {
            if (mine === generation) {
                current = null;
                finish = null;
                speechAnalyser = null;
                setState(SPEECH_IDLE);
            }
            resolve();
        };
        finish = resolve;

        if (audio) playAudio(audio.url, mine, onStart, done, onBlocked);
        else playBrowser(clean, provider === 'browser' || !provider ? (voice ?? browserVoice) : null, mine, onStart, done);
    });

    if (audio?.own) URL.revokeObjectURL(audio.url);
}
