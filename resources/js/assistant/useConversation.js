// A conversa com o assistente, montada dos eventos `.agent-session.updated`
// do terminal dele: cada turno com o que você disse, os passos ao vivo
// (ferramenta, detalhe, o que ele escreveu e pensou) e a resposta.
//
// Toda aba recebe os mesmos eventos e monta o mesmo estado; o que vai pro
// localStorage são só os turnos terminados (por `doneKey`), pra sobreviver
// a reload e aparecer nas outras abas sem duplicar.
import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useRef, useState } from 'react';
import { applyResync, matchPending } from './voiceLogic';

const HISTORY_KEY = 'cockpit:assistant:history';
// Nome antigo (antes de "assistant"): lido só enquanto o novo não existe.
const LEGACY_HISTORY_KEY = 'cockpit:jarvis:history';
const MAX_TURNS = 30;
const MAX_STEPS = 60;
const MAX_STORED_REPLY = 20000;

export const LIVE = ['sending', 'queued', 'working'];
const isLive = (turn) => LIVE.includes(turn.status);

const newId = () => `t${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;

/** "[Cockpit] Tarefa #12 que você mandou pro projeto TechRios terminou. …" → "Tarefa #12 … terminou." */
export function noticeTitle(text) {
    const body = String(text ?? '').replace(/^\[Cockpit\]\s*/, '');
    const first = body.match(/^.*?[.!?](?=\s|$)/)?.[0] ?? body;
    return first.length > 140 ? `${first.slice(0, 139)}…` : first;
}

function readHistory() {
    try {
        const stored = JSON.parse(window.localStorage.getItem(HISTORY_KEY) ?? window.localStorage.getItem(LEGACY_HISTORY_KEY) ?? '[]');
        return Array.isArray(stored) ? stored.filter((t) => t?.doneKey) : [];
    } catch {
        return [];
    }
}

function writeHistory(turns) {
    try {
        const mine = turns.filter((t) => t.doneKey && !isLive(t)).map((t) => ({ ...t, reply: t.reply?.slice(0, MAX_STORED_REPLY) ?? null, expanded: undefined }));
        const byKey = new Map(readHistory().map((t) => [t.doneKey, t]));
        mine.forEach((t) => byKey.set(t.doneKey, t));
        const merged = [...byKey.values()].sort((a, b) => (a.endedAt ?? 0) - (b.endedAt ?? 0)).slice(-MAX_TURNS);
        window.localStorage.setItem(HISTORY_KEY, JSON.stringify(merged));
    } catch {
        // storage cheio/bloqueado: a conversa vale só nesta aba
    }
}

function lastLiveIndex(turns) {
    for (let i = turns.length - 1; i >= 0; i--) if (isLive(turns[i])) return i;
    return -1;
}

function startTurn(summary, now) {
    const text = String(summary ?? '').trim();
    const notice = text.startsWith('[Cockpit]');
    return { id: newId(), you: notice ? noticeTitle(text) : text || null, notice, status: 'working', startedAt: now, endedAt: null, activity: 'Pensando…', steps: [] };
}

/**
 * Um evento do terminal do assistente → turnos novos. Puro (testável à mão
 * no console): não fala, não busca nada.
 */
export function applyEvent(turns, event, now = Date.now()) {
    const s = event.agent_session ?? {};
    const hook = event.hook_event;
    let next = [...turns];
    const patch = (i, data) => {
        next[i] = { ...next[i], ...data };
    };

    // Começo de turno: o seu pedido (já na tela como "enviando") ou um aviso do Cockpit.
    // O pedido pendente é o de mesmo texto: aviso ou mensagem de canal que
    // entra antes é outro turno, não "rouba" o seu.
    if (hook === 'UserPromptSubmit') {
        const pending = matchPending(next, s.summary);
        if (pending >= 0) patch(pending, { status: 'working', startedAt: now, activity: 'Pensando…' });
        else next.push(startTurn(s.summary, now));
        return next;
    }

    if (hook === 'Interrupt') {
        return next.map((t) => (isLive(t) ? { ...t, status: 'interrupted', endedAt: now, activity: null } : t));
    }

    // Fim do turno: a resposta vai no último turno em aberto; os anteriores
    // (pedidos que entraram na fila do mesmo turno) fecham junto.
    if (event.last_message) {
        const doneKey = `${s.id}:${s.finished_at}`;
        next = next.filter((t) => t.doneKey !== doneKey || isLive(t));
        let target = lastLiveIndex(next);
        if (target < 0) {
            next.push({ ...startTurn(null, now), startedAt: null });
            target = next.length - 1;
        }
        next = next.map((t, i) => (i < target && isLive(t) ? { ...t, status: 'done', endedAt: now, activity: null } : t));
        patch(target, { status: 'done', reply: event.last_message, doneKey, endedAt: now, activity: null });
        return next;
    }

    if (s.status === 'running') {
        let live = lastLiveIndex(next);
        // Recarregou a página no meio de um turno: retoma pelo pedido salvo na sessão.
        if (live < 0) {
            next.push(startTurn(s.summary, now));
            live = next.length - 1;
        }
        const turn = next[live];
        const steps = [...turn.steps];
        if (event.step) {
            const step = event.step;
            steps.push({
                at: now,
                tool: step.tool,
                label: step.label,
                detail: step.detail ?? null,
                // O hook manda a última narração do turno a cada passo; mostra só quando é nova.
                narration: step.narration && !steps.some((p) => p.narration === step.narration) ? step.narration : null,
                thinking: step.thinking && !steps.some((p) => p.thinking === step.thinking) ? step.thinking : null,
            });
            if (steps.length > MAX_STEPS) steps.splice(0, steps.length - MAX_STEPS);
        }
        patch(live, { status: turn.status === 'queued' || turn.status === 'sending' ? 'working' : turn.status, activity: s.activity ?? turn.activity, steps });
        return next;
    }

    // Parou sem resposta em texto (encerrou, esperando você).
    if (['idle', 'awaiting_review'].includes(s.status)) {
        return next.map((t) => (t.status === 'working' ? { ...t, status: 'done', endedAt: now, activity: null } : t));
    }

    return next;
}

/** O passo ainda rodando: o último, enquanto a ferramenta não voltou ("Pensando…"). */
export function stepRunning(turn, index) {
    return turn.status === 'working' && index === turn.steps.length - 1 && turn.activity !== 'Pensando…';
}

export function useConversation() {
    const [turns, setTurns] = useState(readHistory);

    useEffect(() => writeHistory(turns), [turns]);

    // Turno que terminou noutra aba (e esta não viu, ex.: abriu depois).
    useEffect(() => {
        const onStorage = (e) => {
            if (e.key !== HISTORY_KEY) return;
            setTurns((current) => {
                const known = new Set(current.map((t) => t.doneKey).filter(Boolean));
                const fresh = readHistory().filter((t) => !known.has(t.doneKey));
                return fresh.length ? [...current, ...fresh].sort((a, b) => (a.endedAt ?? Infinity) - (b.endedAt ?? Infinity)).slice(-MAX_TURNS - 5) : current;
            });
        };
        window.addEventListener('storage', onStorage);
        return () => window.removeEventListener('storage', onStorage);
    }, []);

    const onEvent = useCallback((event) => setTurns((current) => applyEvent(current, event)), []);

    /** Estado real da sessão (evento perdido): fecha o que ficou preso. */
    const resync = useCallback((session) => setTurns((current) => applyResync(current, session)), []);

    /** Seu pedido, já na tela antes do terminal confirmar. Devolve o id. */
    const addPending = useCallback((text) => {
        const id = newId();
        setTurns((current) => [
            ...current,
            { id, you: text, notice: false, status: current.some((t) => t.status === 'working') ? 'queued' : 'sending', startedAt: Date.now(), endedAt: null, activity: null, steps: [] },
        ]);
        return id;
    }, []);

    const failPending = useCallback((id, message) => {
        setTurns((current) => current.map((t) => (t.id === id ? { ...t, status: 'error', error: message, endedAt: Date.now() } : t)));
    }, []);

    return { turns, onEvent, resync, addPending, failPending };
}

/** Tarefas que o assistente mandou pros projetos e ainda não voltaram. */
export function useAssistantTasks(enabled) {
    const [tasks, setTasks] = useState([]);
    // Agendamentos (crons) que o assistente criou: o dock mostra, com Parar.
    const [crons, setCrons] = useState([]);
    const tasksRef = useRef(tasks);
    tasksRef.current = tasks;
    const timer = useRef(null);

    const refresh = useCallback((delay = 0) => {
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(async () => {
            try {
                const data = await getJson(route('assistant.tasks'));
                setTasks(Array.isArray(data?.tasks) ? data.tasks : []);
                setCrons(Array.isArray(data?.crons) ? data.crons : []);
            } catch {
                // sem rede: fica a última lista
            }
        }, delay);
    }, []);

    useEffect(() => {
        if (enabled) refresh();
        return () => window.clearTimeout(timer.current);
    }, [enabled, refresh]);

    /** Evento de um projeto: atualiza o que ele está fazendo; terminou → a tarefa pode ter voltado. */
    const onProjectEvent = useCallback(
        (event) => {
            const s = event.agent_session ?? {};
            if (!tasksRef.current.some((t) => t.project?.id === event.project_id)) return;
            setTasks((current) => current.map((t) => (t.project?.id === event.project_id ? { ...t, status: s.status, activity: s.activity } : t)));
            if (s.status !== 'running') refresh(1200);
        },
        [refresh],
    );

    /** Pede ao assistente pra apagar o agendamento (o cron vive no processo dele). */
    const stopCron = useCallback(async (id) => {
        try {
            const data = await getJson(route('assistant.crons.stop', id), { method: 'POST', headers: xsrfHeader() });
            setCrons(Array.isArray(data?.crons) ? data.crons : []);
        } catch {
            refresh();
        }
    }, [refresh]);

    return { tasks, crons, refresh, onProjectEvent, stopCron };
}

/** Relógio que só anda enquanto `active`. */
export function useNow(active, every = 1000) {
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        if (!active) return undefined;
        setNow(Date.now());
        const id = window.setInterval(() => setNow(Date.now()), every);
        return () => window.clearInterval(id);
    }, [active, every]);
    return now;
}

export function elapsed(from, to) {
    if (!from) return '';
    const seconds = Math.max(0, Math.round((to - from) / 1000));
    if (seconds < 60) return `${seconds}s`;
    const minutes = Math.round(seconds / 60);
    return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)}h${String(minutes % 60).padStart(2, '0')}`;
}
