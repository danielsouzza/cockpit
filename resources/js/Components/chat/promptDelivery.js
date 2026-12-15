export function deliveryShortcut(event) {
    if (!event.ctrlKey || event.altKey || event.shiftKey || event.metaKey) return;
    const key = event.key.toLowerCase();
    if (key === 's') return 'queue';
    if (key === 'x' && event.target.selectionStart === event.target.selectionEnd) return 'live';
}

// Runners anteriores ao suporte de envio durante o turno no WebSocket v1.
export async function sendLivePrompt(wsUrl, { text, attachments }) {
    const url = new URL(wsUrl);
    const token = url.searchParams.get('token');
    if (!token || !/\/ws\/chat\/v1\/claude\/\d+$/.test(url.pathname)) return false;
    url.protocol = url.protocol === 'wss:' ? 'https:' : 'http:';
    url.pathname = url.pathname.replace(/\/ws\/chat\/v1\/claude\/(\d+)$/, '/sessions/$1/prompt');
    url.search = '';
    const response = await fetch(url, {
        method: 'POST', redirect: 'error', credentials: 'omit',
        headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' },
        body: JSON.stringify({ text, attachments }),
    });
    return response.ok && (await response.json()).ok === true;
}

export function nextPrompt(queue, url, state, blocked) {
    const first = queue[0];
    if (blocked || !state?.ready || state.busy || first?.failed || first?.url !== url) return;
    return first;
}

export function finishPrompt(queue, first, accepted) {
    if (queue[0] !== first) return queue;
    return accepted ? queue.slice(1) : [{ ...first, failed: true }, ...queue.slice(1)];
}
