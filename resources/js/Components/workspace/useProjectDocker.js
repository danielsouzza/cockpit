import { useEffect, useRef, useState } from 'react';
import { getJson, xsrfHeader } from '@/lib/http';

export function projectDockerStatus(projectId, { preview = false, signal } = {}) {
    // O Vite pode recarregar o JavaScript de uma aba antes que o HTML
    // entregue a nova lista do Ziggy. A rota do projeto já existe na aba.
    const url = route().has('projects.docker.status')
        ? route('projects.docker.status', projectId)
        : `${route('projects.show', projectId)}/docker/status`;

    return getJson(preview ? `${url}?preview=1` : url, { signal });
}

export default function useProjectDocker(projectId) {
    const [state, setState] = useState({});
    const current = useRef(null);

    const update = (context, changes) => {
        if (current.current !== context) return;
        setState((previous) => ({ ...(previous.id === context.id ? previous : {}), id: context.id, ...changes }));
    };

    useEffect(() => {
        const context = { id: projectId, busy: false, statusRequest: null };
        current.current = context;

        const refresh = async () => {
            if (document.hidden || context.busy || context.statusRequest) return;
            const request = new AbortController();
            context.statusRequest = request;

            try {
                const { running } = await projectDockerStatus(projectId, { signal: request.signal });
                if (!request.signal.aborted) update(context, { running, statusError: null });
            } catch (error) {
                if (!request.signal.aborted) update(context, { running: null, statusError: error.message });
            } finally {
                if (context.statusRequest === request) context.statusRequest = null;
            }
        };

        context.refresh = refresh;
        refresh();
        const timer = window.setInterval(refresh, 5000);
        window.addEventListener('focus', refresh);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            current.current = null;
            context.statusRequest?.abort();
            window.clearInterval(timer);
            window.removeEventListener('focus', refresh);
            document.removeEventListener('visibilitychange', refresh);
        };
    }, [projectId]);

    const view = state.id === projectId ? state : {};
    const toggle = async () => {
        const context = current.current;
        if (!context || context.id !== projectId || context.busy || view.running == null) return;
        const action = view.running ? 'stop' : 'start';
        context.busy = true;
        context.statusRequest?.abort();
        context.statusRequest = null;
        update(context, { action, actionError: null });

        try {
            const { running } = await getJson(route(`projects.docker.${action}`, projectId), { method: 'POST', headers: xsrfHeader() });
            update(context, { running });
        } catch (error) {
            update(context, { actionError: error.message });
        } finally {
            context.busy = false;
            if (current.current === context) {
                await context.refresh();
                update(context, { action: null });
            }
        }
    };

    return {
        running: view.running ?? null,
        checking: view.running == null && !view.statusError,
        action: view.action,
        error: view.actionError ?? view.statusError,
        toggle,
    };
}
