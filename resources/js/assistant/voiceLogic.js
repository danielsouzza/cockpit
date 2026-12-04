// Regras do dock do assistente que não dependem de React nem do navegador
// (testadas em tests/js/assistantVoice.test.mjs, com `node --test`).

const CHANNEL_MARKS = { whatsapp: '(WhatsApp', telegram: '(Telegram' };

/** Canal de onde veio o turno, pela marca do prompt: "(WhatsApp) …", "(Telegram, áudio transcrito) …". */
export function channelOrigin(summary) {
    const text = String(summary ?? '');
    for (const [channel, mark] of Object.entries(CHANNEL_MARKS)) {
        if (text.startsWith(`${mark})`) || text.startsWith(`${mark},`)) return channel;
    }
    return null;
}

const isPending = (turn) => turn.status === 'sending' || turn.status === 'queued';

/**
 * Qual pedido pendente o prompt que começou agora confirma: o de mesmo
 * texto. Pela posição, um aviso do Cockpit ou uma mensagem de canal que
 * entrasse antes "roubava" o seu turno (e a resposta dele saía debaixo da
 * sua pergunta). -1 = nenhum (o prompt é outro turno).
 */
export function matchPending(turns, summary) {
    const text = String(summary ?? '').trim();
    return turns.findIndex((t) => isPending(t) && String(t.you ?? '').trim() === text);
}

/**
 * Falar a resposta agora, depois (o microfone está aberto: a voz entraria
 * no ditado) ou nunca (mudo, ou o turno veio de um canal — a resposta já
 * vai pra lá, e ler em voz alta no computador não é pra quem está longe).
 */
export function speechDecision({ summary, muted, listening }) {
    if (muted || channelOrigin(summary)) return 'never';
    return listening ? 'later' : 'now';
}

/**
 * A fala em frases de até `max` caracteres. Fala longa de uma vez o Chrome
 * corta (~15 s) sem disparar o fim, e o dock ficava em "Falando…".
 */
export function speechChunks(text, max = 220) {
    const clean = String(text ?? '').replace(/\s+/g, ' ').trim();
    if (!clean) return [];

    const sentences = clean.match(/[^.!?…]+(?:[.!?…]+|$)/g).map((s) => s.trim()).filter(Boolean);
    const chunks = [];

    for (const sentence of sentences) {
        for (const piece of splitLong(sentence, max)) {
            const last = chunks.length - 1;
            if (last >= 0 && chunks[last].length + 1 + piece.length <= max) chunks[last] = `${chunks[last]} ${piece}`;
            else chunks.push(piece);
        }
    }

    return chunks;
}

/** Frase maior que `max`: quebra nas vírgulas, e senão entre palavras. */
function splitLong(sentence, max) {
    if (sentence.length <= max) return [sentence];
    const pieces = [];
    let current = '';
    for (const word of sentence.split(' ')) {
        if (current && current.length + 1 + word.length > max) {
            pieces.push(current);
            current = word;
        } else {
            current = current ? `${current} ${word}` : word;
        }
    }
    if (current) pieces.push(current);
    return pieces;
}

/** Pedido "enviando" há mais que isso, com o assistente parado: não chegou. */
export const LOST_AFTER_MS = 60_000;

/**
 * Estado real da sessão (buscado ao abrir, ao voltar pra aba e ao
 * reconectar) → turnos corrigidos. Sem isso, um evento perdido (sono do
 * notebook, Wi-Fi, payload grande) deixava o turno em "Pensando…" ou
 * "Enviando…" pra sempre.
 */
export function applyResync(turns, session, now = Date.now()) {
    const status = session?.status;

    if (status === 'running') {
        if (turns.some((t) => t.status === 'working')) return turns;
        return [...turns, { id: `r${now.toString(36)}`, you: String(session.summary ?? '').trim() || null, notice: String(session.summary ?? '').startsWith('[Cockpit]'), status: 'working', startedAt: now, endedAt: null, activity: session.activity ?? 'Pensando…', steps: [] }];
    }

    if (status === 'idle' || status === 'awaiting_review') {
        return turns.map((t) => {
            if (t.status === 'working') return { ...t, status: 'done', endedAt: now, activity: null };
            if (isPending(t) && now - (t.startedAt ?? now) > LOST_AFTER_MS) return { ...t, status: 'error', error: 'O pedido não chegou ao assistente. Mande de novo.', endedAt: now };
            return t;
        });
    }

    return turns;
}

// Falhas do ditado do Claude que passam sozinhas (conexão caiu, serviço
// piscou): tenta de novo antes de trocar pro ditado do navegador.
const TRANSIENT = ['closed', 'socket_error', 'transcript_error', 'cut'];

/** Erro passageiro do ditado (não desliga o ditado do Claude na primeira vez). */
export function transientDictationError(code) {
    return TRANSIENT.includes(code);
}

/** O ditado caiu no meio: o que já tinha sido entendido não some (nem é enviado pela metade). */
export function lostDictationMessage(text) {
    const said = String(text ?? '').replace(/\s+/g, ' ').trim();
    return said ? `O ditado caiu no meio. Eu tinha entendido: «${said}». Fale de novo ou escreva no painel.` : 'O ditado caiu no meio. Fale de novo.';
}
