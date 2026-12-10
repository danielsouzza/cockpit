import { useCallback, useEffect, useState } from 'react';

// Helpers compartilhados da sidebar/flyout/notificações — formato da
// prop `spaces` (App\Domain\Projects\Presenters\SpaceTree).

export const STATUS_LABEL = {
    running: 'Em execução',
    needs_input: 'Com dúvida',
    awaiting_review: 'Terminou',
    idle: 'Ocioso',
    stopped: 'Parado',
};

// Status "do espaço" = o mais urgente entre principal + instâncias.
const PRIORITY = { needs_input: 3, running: 2, awaiting_review: 1, idle: 0, stopped: -1 };

// Status exibido da pasta: o do agente; ocioso com containers desligados = parado.
export function folderStatus(folder) {
    const status = folder?.status ?? 'idle';
    return status === 'idle' && folder?.online === false ? 'stopped' : status;
}

// Texto do status: rodando mostra o que o Claude está fazendo agora.
export function statusText(folder) {
    const status = folderStatus(folder);
    return status === 'running' && folder?.activity ? folder.activity : STATUS_LABEL[status] ?? STATUS_LABEL.idle;
}

// Pastas do espaço: principal, instâncias e, no monorepo, os projetos de
// dentro da pasta (`members`), cada um com as instâncias dele.
export function folders(space) {
    return [space, ...(space.instances ?? []), ...(space.members ?? []).flatMap((m) => [m, ...(m.instances ?? [])])];
}

// Linhas pra mostrar o espaço: { folder, label, sub, depth }. No monorepo,
// a principal é a raiz e os projetos de dentro vêm com o nome deles.
export function folderRows(space) {
    const instanceRow = (depth) => (i) => ({ folder: i, label: i.branch || i.name, sub: null, depth });
    return [
        { folder: space, label: 'principal', sub: space.monorepo ? 'raiz' : space.branch, depth: 0 },
        ...(space.instances ?? []).map(instanceRow(0)),
        ...(space.members ?? []).flatMap((m) => [{ folder: m, label: m.name, sub: m.branch, depth: 0, member: true }, ...(m.instances ?? []).map(instanceRow(1))]),
    ];
}

export function spaceStatus(space) {
    return folders(space).map(folderStatus).reduce((best, s) => ((PRIORITY[s] ?? 0) > (PRIORITY[best] ?? 0) ? s : best));
}

// Pasta que define o status do espaço (pra mostrar a atividade dela).
export function spaceLead(space) {
    const status = spaceStatus(space);
    return folders(space).find((f) => folderStatus(f) === status) ?? space;
}

export function activeCount(space) {
    return folders(space).filter((f) => f.status === 'running' || f.status === 'needs_input').length;
}

export function isActiveFolder(folder) {
    return folder.online === true || folder.status === 'running' || folder.status === 'needs_input';
}

export function applySessionUpdate(spaces, projectId, agentSession) {
    const patch = (f) =>
        f.id === projectId
            ? { ...f, status: agentSession.status, activity: agentSession.activity ?? null, summary: agentSession.summary ?? f.summary, updated_at: agentSession.finished_at ?? agentSession.started_at ?? f.updated_at }
            : f;

    const withInstances = (f) => ({ ...patch(f), instances: (f.instances ?? []).map(patch) });

    return spaces.map((s) => ({ ...withInstances(s), members: (s.members ?? []).map(withInstances) }));
}

export function findFolder(spaces, projectId) {
    for (const s of spaces) {
        for (const f of folders(s)) {
            if (f.id === projectId) return { space: s, folder: f };
        }
    }
    return null;
}

// Cor estável por nome — o "avatar" quadradinho de cada espaço.
const HUES = [215, 200, 160, 30, 340, 120, 45, 75, 180, 10];
export function spaceColor(name = '') {
    let h = 0;
    for (const ch of name) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
    return `hsl(${HUES[h % HUES.length]} 55% 62%)`;
}

export function currentProjectId(url) {
    const m = /^\/projects\/(\d+)(?:[/?#]|$)/.exec(url ?? '');
    return m ? Number(m[1]) : null;
}

const lastFolderKey = (spaceId) => `cockpit:last-space-folder:${spaceId}`;

export function rememberSpaceFolder(spaceId, folderId) {
    try {
        window.localStorage.setItem(lastFolderKey(spaceId), String(folderId));
    } catch {
        // Storage pode estar bloqueado pelo navegador.
    }
}

export function lastSpaceFolder(space) {
    try {
        const savedId = window.localStorage.getItem(lastFolderKey(space.id));
        return folders(space).find((folder) => String(folder.id) === savedId) ?? space;
    } catch {
        return space;
    }
}

// Espaços fixados na lateral (por navegador). Sem fixar, o espaço só
// aparece no flyout do hover — a lateral não repete a lista inteira.
const PIN_KEY = 'cockpit:pinned-spaces';
const PIN_EVENT = 'cockpit:pinned-spaces';

function readPins() {
    try {
        const v = JSON.parse(window.localStorage.getItem(PIN_KEY) ?? '[]');
        return Array.isArray(v) ? v.map(String) : [];
    } catch {
        return [];
    }
}

export function usePinnedSpaces() {
    const [pinned, setPinned] = useState(readPins);

    useEffect(() => {
        const sync = () => setPinned(readPins());
        window.addEventListener(PIN_EVENT, sync);
        window.addEventListener('storage', sync);
        return () => {
            window.removeEventListener(PIN_EVENT, sync);
            window.removeEventListener('storage', sync);
        };
    }, []);

    const togglePin = useCallback((id) => {
        const key = String(id);
        const current = readPins();
        const next = current.includes(key) ? current.filter((x) => x !== key) : [...current, key];
        try {
            window.localStorage.setItem(PIN_KEY, JSON.stringify(next));
        } catch {
            // storage bloqueado
        }
        window.dispatchEvent(new Event(PIN_EVENT));
    }, []);

    return [pinned, togglePin];
}
