// Lugar do dock na barra do topo. O dock é montado uma vez só (app.jsx),
// fora das páginas: navegar não perde ditado, turno em andamento nem a
// conexão. Ele se desenha (portal) no encaixe que o AuthenticatedLayout de
// cada página deixa no topo.
import { useSyncExternalStore } from 'react';

let slot = null;
const listeners = new Set();

/** Ref do encaixe no layout (null quando a página sai). */
export function setDockSlot(element) {
    slot = element;
    listeners.forEach((fn) => fn());
}

export function useDockSlot() {
    return useSyncExternalStore(
        (fn) => {
            listeners.add(fn);
            return () => listeners.delete(fn);
        },
        () => slot,
        () => null,
    );
}
