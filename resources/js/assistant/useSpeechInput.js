// Fala → texto com a Web Speech API (Chrome/Edge). O áudio é transcrito
// pelo serviço do navegador (Google/Microsoft), não localmente.
import { useCallback, useEffect, useRef, useState } from 'react';

const Recognition = typeof window !== 'undefined' ? window.SpeechRecognition ?? window.webkitSpeechRecognition : undefined;

export const speechInputSupported = Boolean(Recognition);

// Erros que não adianta tentar de novo (sem permissão, sem rede, sem mic).
const FATAL = ['not-allowed', 'service-not-allowed', 'audio-capture', 'network', 'language-not-supported'];

/**
 * start() começa a ouvir; stop() encerra e chama onFinal(texto);
 * cancel() descarta; pause()/resume() param e voltam sem perder o texto.
 *
 * A API não tem pausa: pausar encerra o reconhecedor guardando o texto, e
 * retomar abre outro que continua acumulando. O Chrome também encerra
 * sozinho depois de um silêncio ou ~1 min — aí reabre e segue, em vez de
 * mandar o texto pela metade.
 */
export function useSpeechInput({ lang = 'pt-BR', onFinal, onError } = {}) {
    const [listening, setListening] = useState(false); // gravando ou pausado
    const [paused, setPaused] = useState(false);
    const [transcript, setTranscript] = useState('');
    const recRef = useRef(null);
    const finalRef = useRef('');
    const modeRef = useRef('idle'); // idle | recording | paused
    const endRef = useRef(null); // o que fazer quando o reconhecedor encerrar: send | pause | cancel
    const callbacks = useRef({ onFinal, onError });
    callbacks.current = { onFinal, onError };

    const show = (interim = '') => setTranscript(`${finalRef.current} ${interim}`.replace(/\s+/g, ' ').trim());

    const finish = useCallback((send) => {
        modeRef.current = 'idle';
        setListening(false);
        setPaused(false);
        const text = finalRef.current.replace(/\s+/g, ' ').trim();
        finalRef.current = '';
        if (send && text) callbacks.current.onFinal?.(text);
        if (!send) setTranscript('');
    }, []);

    const spawn = useCallback(() => {
        const rec = new Recognition();
        rec.lang = lang;
        rec.continuous = true;
        rec.interimResults = true;

        rec.onresult = (event) => {
            let interim = '';
            for (let i = event.resultIndex; i < event.results.length; i++) {
                const result = event.results[i];
                if (result.isFinal) finalRef.current += ` ${result[0].transcript}`;
                else interim += result[0].transcript;
            }
            show(interim);
        };

        rec.onerror = (event) => {
            // "no-speech"/"aborted" são normais (silêncio, cancelou).
            if (['no-speech', 'aborted'].includes(event.error)) return;
            // Fatal (ex.: "network" no meio de um ditado longo): encerra, mas
            // o que já tinha sido entendido vai junto no erro, não some.
            if (FATAL.includes(event.error)) {
                modeRef.current = 'idle';
                endRef.current = 'cancel';
            }
            callbacks.current.onError?.(event.error, FATAL.includes(event.error) ? finalRef.current.replace(/\s+/g, ' ').trim() : '');
        };

        rec.onend = () => {
            recRef.current = null;
            const action = endRef.current;
            endRef.current = null;
            show();

            if (action === 'send') return finish(true);
            if (action === 'cancel') return finish(false);
            // Pausou (ou o navegador encerrou sozinho): se está gravando — inclusive
            // se retomou antes deste fim chegar —, abre outro e continua.
            if (modeRef.current === 'recording') spawn();
        };

        recRef.current = rec;
        rec.start();
    }, [lang, finish]);

    const start = useCallback(() => {
        if (!Recognition || modeRef.current !== 'idle') return;
        finalRef.current = '';
        setTranscript('');
        modeRef.current = 'recording';
        setListening(true);
        setPaused(false);
        spawn();
    }, [spawn]);

    const stop = useCallback(() => {
        if (modeRef.current === 'idle') return;
        if (recRef.current) {
            modeRef.current = 'idle';
            endRef.current = 'send';
            recRef.current.stop();
        } else {
            finish(true); // pausado: nada gravando, manda o que tem
        }
    }, [finish]);

    const pause = useCallback(() => {
        if (modeRef.current !== 'recording') return;
        modeRef.current = 'paused';
        setPaused(true);
        endRef.current = 'pause';
        recRef.current?.stop();
    }, []);

    const resume = useCallback(() => {
        if (modeRef.current !== 'paused') return;
        modeRef.current = 'recording';
        setPaused(false);
        if (!recRef.current) spawn(); // senão o onend do pause reabre
    }, [spawn]);

    const cancel = useCallback(() => {
        if (modeRef.current === 'idle' && !recRef.current) return;
        if (recRef.current) {
            modeRef.current = 'idle';
            endRef.current = 'cancel';
            recRef.current.abort();
        } else {
            finish(false);
        }
    }, [finish]);

    useEffect(() => () => {
        modeRef.current = 'idle';
        endRef.current = 'cancel';
        recRef.current?.abort();
    }, []);

    return { listening, paused, transcript, start, stop, pause, resume, cancel };
}
