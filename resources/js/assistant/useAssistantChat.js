import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useRef, useState } from 'react';

const defaults = { agent: 'claude', agents: ['claude'], accounts: [], model: null };

export function useAssistantChat(active) {
    const [configuration, setConfiguration] = useState(defaults);
    const revision = useRef(0);

    useEffect(() => {
        if (!active) return undefined;
        const controller = new AbortController();
        let checking = false;
        const refresh = async () => {
            if (checking) return;
            checking = true;
            const version = revision.current;
            try {
                const result = await getJson(route('assistant.chat'), { signal: controller.signal });
                if (!controller.signal.aborted && revision.current === version) setConfiguration(result);
            } catch {
                // Keep the current chat connected while preferences are unavailable.
            } finally {
                checking = false;
            }
        };
        refresh();
        const timer = setInterval(refresh, 5000);
        return () => {
            controller.abort();
            clearInterval(timer);
        };
    }, [active]);

    const update = useCallback(async (changes) => {
        const version = ++revision.current;
        try {
            const result = await getJson(route('assistant.chat.update'), {
                method: 'PUT',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json' },
                body: JSON.stringify(changes),
            });
            if (revision.current === version) setConfiguration(result);
        } finally {
            if (revision.current === version) revision.current++;
        }
    }, []);

    return { configuration, update };
}
