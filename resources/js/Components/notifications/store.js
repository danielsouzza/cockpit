// Notificações de agente — guardadas no localStorage (por navegador),
// sincronizadas entre componentes/abas via evento.
import { useEffect, useState } from 'react';

const KEY = 'cockpit:notifications';
const EVENT = 'cockpit:notifications';
const MAX = 40;

function read() {
    try {
        return JSON.parse(window.localStorage.getItem(KEY) ?? '[]');
    } catch {
        return [];
    }
}

function write(items) {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(items.slice(0, MAX)));
    } catch {
        // storage bloqueado — segue só em memória nesta página
    }
    window.dispatchEvent(new Event(EVENT));
}

// Cada aba aberta recebe o mesmo broadcast: mesma chave (sessão +
// status) em 15s entra uma vez só. `fresh: false` = outra aba já gravou.
export function pushNotification({ key, ...n }) {
    const items = read();
    const existing = key && items.find((i) => i.key === key && Date.now() - new Date(i.at).getTime() < 15000);
    if (existing) return { ...existing, fresh: false };

    const item = { id: `${n.projectId}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`, key, read: false, at: new Date().toISOString(), ...n };
    write([item, ...items]);
    return { ...item, fresh: true };
}

export function markAllRead() {
    write(read().map((n) => ({ ...n, read: true })));
}

export function markRead(id) {
    write(read().map((n) => (n.id === id ? { ...n, read: true } : n)));
}

export function clearNotifications() {
    write([]);
}

export function useNotifications() {
    const [items, setItems] = useState(read);

    useEffect(() => {
        const sync = () => setItems(read());
        window.addEventListener(EVENT, sync);
        window.addEventListener('storage', sync);
        return () => {
            window.removeEventListener(EVENT, sync);
            window.removeEventListener('storage', sync);
        };
    }, []);

    return items;
}
