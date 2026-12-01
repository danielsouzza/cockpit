// Cockpit como app instalável (PWA): service worker, botão "Instalar",
// contador no ícone e notificações do sistema que, clicadas, focam a
// janela do app e abrem o projeto.
//
// Importado cedo (app.jsx): o `beforeinstallprompt` chega uma vez só,
// logo no carregamento. `http://*.localhost` já é contexto seguro.
import { useEffect, useState } from 'react';

const supported = 'serviceWorker' in navigator && window.isSecureContext;

if (supported) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

/* — "Instalar" — */
let installEvent = null;
const installListeners = new Set();
const installChanged = () => installListeners.forEach((fn) => fn());

window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault(); // o botão do topo pergunta na hora certa
    installEvent = e;
    installChanged();
});
window.addEventListener('appinstalled', () => {
    installEvent = null;
    installChanged();
});

/** canInstall: o navegador ofereceu e o app ainda não está instalado. */
export function useInstallPrompt() {
    const [canInstall, setCanInstall] = useState(Boolean(installEvent));

    useEffect(() => {
        const update = () => setCanInstall(Boolean(installEvent));
        installListeners.add(update);
        update();
        return () => installListeners.delete(update);
    }, []);

    const install = async () => {
        if (!installEvent) return;
        installEvent.prompt();
        await installEvent.userChoice.catch(() => null);
        installEvent = null;
        installChanged();
    };

    return { canInstall, install };
}

/* — contador no ícone do app (Chrome/Edge instalado; no resto, nada) — */
export function setAppBadge(count) {
    if (!('setAppBadge' in navigator)) return;
    (count > 0 ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(() => {});
}

/* — notificação do sistema — */
const openListeners = new Set();

if (supported) {
    // O service worker avisa qual notificação foi clicada (public/sw.js).
    navigator.serviceWorker.addEventListener('message', (e) => {
        if (e.data?.type === 'notification-open') openListeners.forEach((fn) => fn(e.data.data ?? {}));
    });
}

/** fn(data) quando uma notificação é clicada; data é o que foi passado em notify(). */
export function onNotificationOpen(fn) {
    openListeners.add(fn);
    return () => openListeners.delete(fn);
}

/**
 * Pelo service worker quando dá (no app instalado o clique foca a janela
 * dele); senão, `new Notification` com o mesmo clique.
 */
export async function notify(title, { body, tag, data = {} } = {}) {
    if (!('Notification' in window) || Notification.permission !== 'granted') return;
    const options = { body, tag, data, icon: '/app-icons/icon-192.png' };

    try {
        const registration = supported ? await navigator.serviceWorker.getRegistration() : null;
        if (registration) return await registration.showNotification(title, options);
    } catch {
        // cai pro jeito de sempre
    }

    const native = new Notification(title, options);
    native.onclick = () => {
        window.focus();
        openListeners.forEach((fn) => fn(data));
        native.close();
    };
}
