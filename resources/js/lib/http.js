// fetch JSON do próprio Laravel: erro vira Error(message do backend).
export async function getJson(url, options = {}) {
    const response = await fetch(url, { ...options, headers: { Accept: 'application/json', ...options.headers } });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.message ?? `HTTP ${response.status}`);
    return json;
}

// Header CSRF pra fetch POST (o mesmo cookie que o axios/Inertia usa).
export function xsrfHeader() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? { 'X-XSRF-TOKEN': decodeURIComponent(match[1]) } : {};
}
