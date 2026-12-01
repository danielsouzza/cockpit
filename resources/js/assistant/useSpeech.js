// Estado da fala pra tela, valendo entre abas/janelas (ex.: o app instalado
// e uma aba do navegador): só uma fala de cada vez, e os botões de uma aba
// controlam a fala que está tocando em outra.
import { useEffect, useState } from 'react';
import { getSpeechState, pauseSpeaking, resumeSpeaking, seekSpeaking, SPEECH_IDLE, stopSpeaking, subscribeSpeech } from './speak';

const TAB = Math.random().toString(36).slice(2);
const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('cockpit-assistant-speech') : null;

const local = { pause: pauseSpeaking, resume: resumeSpeaking, stop: stopSpeaking, seek: seekSpeaking };
let remote = SPEECH_IDLE; // a fala de outra aba, quando há
const listeners = new Set();
const notify = () => listeners.forEach((fn) => fn());

let previous = getSpeechState();
subscribeSpeech((state) => {
    // Começou a falar aqui: as outras abas param.
    if (previous.status === 'idle' && state.status !== 'idle') channel?.postMessage({ type: 'cmd', cmd: 'stop', from: TAB });
    previous = state;
    channel?.postMessage({ type: 'state', state, from: TAB });
    notify();
});

channel?.addEventListener('message', ({ data }) => {
    if (!data || data.from === TAB) return;
    if (data.type === 'state') {
        remote = data.state ?? SPEECH_IDLE;
        notify();
    } else if (data.type === 'cmd' && getSpeechState().status !== 'idle') {
        local[data.cmd]?.(data.value);
    }
});

// Aba fechando no meio da fala: as outras não ficam com controles mortos.
window.addEventListener('pagehide', () => {
    if (getSpeechState().status !== 'idle') channel?.postMessage({ type: 'state', state: SPEECH_IDLE, from: TAB });
});

function control(cmd, value) {
    if (getSpeechState().status !== 'idle') local[cmd](value);
    else channel?.postMessage({ type: 'cmd', cmd, value, from: TAB });
}

export const speechControls = {
    pause: () => control('pause'),
    resume: () => control('resume'),
    stop: () => control('stop'),
    seek: (fraction) => control('seek', fraction),
};

/** A fala em andamento (desta aba ou de outra), ou SPEECH_IDLE. */
export function useSpeech() {
    const read = () => {
        const mine = getSpeechState();
        return mine.status !== 'idle' ? mine : remote;
    };
    const [state, setState] = useState(read);

    useEffect(() => {
        const update = () => setState(read());
        listeners.add(update);
        update();
        return () => listeners.delete(update);
    }, []);

    return state;
}
