// Fala → texto com a Web Speech API (Chrome/Edge). O áudio é transcrito
// pelo serviço do navegador (Google/Microsoft), não localmente.
import { useCallback, useEffect, useRef, useState } from 'react';

const Recognition = typeof window !== 'undefined' ? window.SpeechRecognition ?? window.webkitSpeechRecognition : undefined;

export const speechInputSupported = Boolean(Recognition);

/**
 * start() começa a ouvir; stop() encerra e chama onFinal(texto) quando
 * o navegador entrega o resultado; cancel() descarta.
 */
export function useSpeechInput({ lang = 'pt-BR', onFinal, onError } = {}) {
    const [listening, setListening] = useState(false);
    const [transcript, setTranscript] = useState('');
    const recRef = useRef(null);
    const finalRef = useRef('');
    const sendRef = useRef(false);
    const callbacks = useRef({ onFinal, onError });
    callbacks.current = { onFinal, onError };

    const start = useCallback(() => {
        if (!Recognition || recRef.current) return;

        const rec = new Recognition();
        rec.lang = lang;
        rec.continuous = true;
        rec.interimResults = true;

        finalRef.current = '';
        sendRef.current = true;
        setTranscript('');

        rec.onresult = (event) => {
            let interim = '';
            for (let i = event.resultIndex; i < event.results.length; i++) {
                const result = event.results[i];
                if (result.isFinal) finalRef.current += result[0].transcript;
                else interim += result[0].transcript;
            }
            setTranscript((finalRef.current + interim).trim());
        };

        rec.onerror = (event) => {
            // "no-speech"/"aborted" são normais (soltou sem falar, cancelou).
            if (!['no-speech', 'aborted'].includes(event.error)) callbacks.current.onError?.(event.error);
        };

        rec.onend = () => {
            recRef.current = null;
            setListening(false);
            const text = finalRef.current.trim();
            if (sendRef.current && text) callbacks.current.onFinal?.(text);
        };

        recRef.current = rec;
        rec.start();
        setListening(true);
    }, [lang]);

    const stop = useCallback(() => recRef.current?.stop(), []);

    const cancel = useCallback(() => {
        sendRef.current = false;
        recRef.current?.abort();
        setTranscript('');
    }, []);

    useEffect(() => () => recRef.current?.abort(), []);

    return { listening, transcript, start, stop, cancel };
}
