// Service worker do Cockpit (PWA). De propósito mínimo:
// - guarda só a página de fora do ar ('/offline.html');
// - navegação tenta a rede e, sem resposta, mostra essa página;
// - API, Inertia e assets vão direto pra rede, sem cache: nada de tela velha;
// - clique numa notificação foca a janela do app e abre o projeto.
const CACHE = 'cockpit-offline-v1';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll([OFFLINE, '/favicon.svg'])).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    // A página de fora do ar usa o ícone: serve do cache quando o Cockpit cai.
    if (request.method === 'GET' && new URL(request.url).pathname === '/favicon.svg') {
        event.respondWith(fetch(request).catch(() => caches.match('/favicon.svg')));
        return;
    }

    if (request.mode !== 'navigate') return;

    event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const data = event.notification.data ?? {};

    // Janela aberta: foca e ela navega pelo Inertia (sem recarregar a página).
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
            const open = windows.find((w) => new URL(w.url).origin === self.location.origin);
            if (!open) return self.clients.openWindow(new URL(data.url ?? '/', self.location.origin).href);
            open.postMessage({ type: 'notification-open', data });
            return open.focus();
        }),
    );
});
