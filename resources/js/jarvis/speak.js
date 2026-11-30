// Texto → voz. Pede o áudio ao Laravel (ElevenLabs, chave fica no
// servidor); 204 = sem ElevenLabs configurada → voz do navegador.
import { xsrfHeader } from '@/lib/http';

let currentAudio = null;
// Voz do navegador escolhida em Configurações (prop compartilhada `assistant.voice`).
let browserVoice = null;
export function setBrowserVoice(name) {
    browserVoice = name || null;
}
let generation = 0;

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
    if (currentAudio) {
        currentAudio.pause();
        currentAudio = null;
    }
    window.speechSynthesis?.cancel();
}

function speakWithBrowser(text, voiceName) {
    return new Promise((resolve) => {
        if (!window.speechSynthesis) return resolve();

        const utterance = new SpeechSynthesisUtterance(text);
        utterance.lang = 'pt-BR';
        const voices = window.speechSynthesis.getVoices();
        // Voz escolhida em Configurações; senão a primeira pt-BR.
        const voice = (voiceName && voices.find((v) => v.name === voiceName)) || voices.find((v) => v.lang?.toLowerCase().startsWith('pt-br'));
        if (voice) utterance.voice = voice;
        utterance.onend = resolve;
        utterance.onerror = resolve;
        window.speechSynthesis.speak(utterance);
    });
}

/**
 * Fala `text`, interrompendo o que estiver tocando. Resolve quando
 * termina (ou quando outra fala a interrompe).
 */
export async function speak(text, { onStart, provider, voice } = {}) {
    const clean = cleanForSpeech(text);
    if (!clean) return;

    stopSpeaking();
    const mine = generation;

    try {
        const response = await fetch(route('assistant.speech'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'audio/mpeg', ...xsrfHeader() },
            // provider/voice: só a prévia de Configurações manda; o resto usa o salvo.
            body: JSON.stringify({ text: clean, provider, voice }),
        });

        if (mine !== generation) return;

        if (response.status === 200) {
            const url = URL.createObjectURL(await response.blob());
            if (mine !== generation) return URL.revokeObjectURL(url);

            const audio = new Audio(url);
            currentAudio = audio;
            onStart?.();
            await new Promise((resolve) => {
                audio.onended = resolve;
                audio.onerror = resolve;
                audio.onpause = resolve;
                audio.play().catch(resolve);
            });
            URL.revokeObjectURL(url);
            return;
        }
    } catch {
        // rede/servidor: cai pra voz do navegador
    }

    if (mine !== generation) return;
    onStart?.();
    await speakWithBrowser(clean, provider === 'browser' || !provider ? voice ?? browserVoice : null);
}
