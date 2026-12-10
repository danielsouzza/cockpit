// Layout da tela Workspace: matriz fixa COLS × ROWS que sempre preenche a
// tela. Cada quadro ocupa um retângulo de células. Funções puras — a
// página chama a cada gesto (redimensionar, reordenar, adicionar) pra
// mostrar o resultado ao vivo, e salva só ao soltar.

export const COLS = 12;
export const ROWS = 4;
export const MIN_W = 3;
export const MIN_H = 1;
export const DEFAULT_SIZE = { w: 6, h: 2 };

const clamp = (v, min, max) => Math.min(max, Math.max(min, v));
const area = (it) => it.w * it.h;

/** First-fit (linha a linha, da esquerda pra direita) na ordem da fila. */
function pack(items, cols, rows) {
    const used = Array.from({ length: rows }, () => Array(cols).fill(false));
    const free = (x, y, w, h) => {
        for (let r = y; r < y + h; r++) for (let c = x; c < x + w; c++) if (used[r][c]) return false;
        return true;
    };
    const placed = [];

    for (const it of items) {
        let spot = null;
        for (let y = 0; y + it.h <= rows && !spot; y++) {
            for (let x = 0; x + it.w <= cols && !spot; x++) {
                if (free(x, y, it.w, it.h)) spot = { x, y };
            }
        }
        if (!spot) return null;
        for (let r = spot.y; r < spot.y + it.h; r++) for (let c = spot.x; c < spot.x + it.w; c++) used[r][c] = true;
        placed.push({ ...it, ...spot });
    }

    return placed;
}

const shrinkable = (it) => it.w > MIN_W || it.h > MIN_H;

// Terminal confortável é mais largo que alto (~1.6:1 em pixels).
const IDEAL_RATIO = 1.6;

/** Cortes possíveis de uma célula, o de melhor formato primeiro. */
function shrinkMoves(it, cellAspect) {
    const moves = [];
    if (it.w > MIN_W) moves.push({ w: it.w - 1, h: it.h });
    if (it.h > MIN_H) moves.push({ w: it.w, h: it.h - 1 });
    // Achatado (poucas linhas visíveis) pesa o dobro de estreito.
    const penalty = (m) => {
        const r = Math.log((m.w * cellAspect) / m.h / IDEAL_RATIO);
        return r > 0 ? r * 2 : -r;
    };
    return moves.sort((a, b) => penalty(a) - penalty(b));
}

/**
 * Próximo corte: se algum corte já faz tudo caber, usa ele (no maior
 * quadro possível); senão corta o maior quadro no formato que fica melhor.
 */
function shrinkStep(work, focusId, cols, rows, cellAspect, allowFocus = false) {
    const candidates = work
        .map((it, index) => ({ it, index }))
        .filter(({ it }) => (allowFocus || it.id !== focusId) && shrinkable(it))
        // Maior área primeiro; empate → o mais atrás na fila.
        .sort((a, b) => area(b.it) - area(a.it) || b.index - a.index);
    if (candidates.length === 0) return false;

    for (const { it } of candidates) {
        for (const m of shrinkMoves(it, cellAspect)) {
            const trial = work.map((x) => (x === it ? { ...x, ...m } : x));
            if (pack(trial, cols, rows)) {
                Object.assign(it, m);
                return true;
            }
        }
    }

    Object.assign(candidates[0].it, shrinkMoves(candidates[0].it, cellAspect)[0]);
    return true;
}

/** Estica os quadros pra cobrir células vazias vizinhas (tela sempre cheia). */
function fillHoles(placed, cols, rows) {
    const owner = Array.from({ length: rows }, () => Array(cols).fill(null));
    const mark = (it, value) => {
        for (let r = it.y; r < it.y + it.h; r++) for (let c = it.x; c < it.x + it.w; c++) owner[r][c] = value;
    };
    placed.forEach((it) => mark(it, it.id));

    const colFree = (c, y, h) => c >= 0 && c < cols && Array.from({ length: h }, (_, i) => owner[y + i][c]).every((v) => v === null);
    const rowFree = (r, x, w) => r >= 0 && r < rows && Array.from({ length: w }, (_, i) => owner[r][x + i]).every((v) => v === null);

    let changed = true;
    while (changed) {
        changed = false;
        for (const it of placed) {
            const grow = (test, apply) => {
                while (test()) {
                    apply();
                    mark(it, it.id);
                    changed = true;
                }
            };
            grow(() => colFree(it.x + it.w, it.y, it.h), () => { it.w += 1; });
            grow(() => rowFree(it.y + it.h, it.x, it.w), () => { it.h += 1; });
            grow(() => colFree(it.x - 1, it.y, it.h), () => { it.x -= 1; it.w += 1; });
            grow(() => rowFree(it.y - 1, it.x, it.w), () => { it.y -= 1; it.h += 1; });
        }
    }

    return placed;
}

/**
 * items: [{ id, w, h, pinned }] na ordem da fila. focusId: o quadro que
 * está sendo mexido (redimensionado, arrastado ou recém-adicionado) — é
 * o último a encolher e nunca sai. Quando nem tudo no mínimo cabe, sai o
 * último da fila que não for fixado. cellAspect = largura/altura de uma
 * célula em pixels (decide se encolhe na largura ou na altura).
 *
 * @returns {{ placed: Array<{id, x, y, w, h}>, removed: Array<id> }}
 */
export function layout(items, focusId = null, { cols = COLS, rows = ROWS, cellAspect = 0.6 } = {}) {
    const removed = [];
    const original = items.map((it) => ({
        ...it,
        w: clamp(it.w ?? DEFAULT_SIZE.w, MIN_W, cols),
        h: clamp(it.h ?? DEFAULT_SIZE.h, MIN_H, rows),
    }));
    let work = original.map((it) => ({ ...it }));

    for (;;) {
        const placed = pack(work, cols, rows);
        if (placed) return { placed: fillHoles(placed, cols, rows), removed };

        if (shrinkStep(work, focusId, cols, rows, cellAspect)) continue;

        const park = (pred) => {
            const idx = work.map((it) => pred(it)).lastIndexOf(true);
            if (idx < 0) return false;
            removed.push(work[idx].id);
            // Recomeça dos tamanhos pedidos, sem quem saiu.
            work = original.filter((it) => !removed.includes(it.id)).map((it) => ({ ...it }));
            return true;
        };

        if (park((it) => it.id !== focusId && !it.pinned)) continue;

        // Sobrou só fixado + foco: o foco é que cede.
        if (shrinkStep(work, focusId, cols, rows, cellAspect, true)) continue;

        if (park((it) => it.id !== focusId)) continue;

        // Só o foco, no mínimo, e mesmo assim não coube: matriz menor que o mínimo.
        return { placed: [], removed: [...removed, ...work.map((it) => it.id)] };
    }
}

/** Divide um quadro sem mover os demais. */
export function splitPane(pane, id, axis, before = false) {
    const size = axis === 'x' ? 'w' : 'h';
    const min = axis === 'x' ? MIN_W : MIN_H;
    if (!pane || pane[size] < min * 2) return null;

    const firstSize = Math.ceil(pane[size] / 2);
    const first = { ...pane, [size]: firstSize };
    const second = { ...pane, [axis]: pane[axis] + firstSize, [size]: pane[size] - firstSize };

    return before ? [second, { ...first, id }] : [first, { ...second, id }];
}

/** Reocupa espaço livre mantendo as divisões que ainda cabem. */
export function expandPanes(panes) {
    return fillHoles(panes.map((pane) => ({ ...pane })), COLS, ROWS);
}

/** A posição salva ainda é válida (dentro da matriz, sem sobreposição)? */
export function isValidPlacement(items, cols = COLS, rows = ROWS) {
    const used = new Set();
    for (const it of items) {
        if (it.x == null || it.y == null || it.w < 1 || it.h < 1 || it.x + it.w > cols || it.y + it.h > rows) return false;
        for (let r = it.y; r < it.y + it.h; r++) {
            for (let c = it.x; c < it.x + it.w; c++) {
                const key = `${r}:${c}`;
                if (used.has(key)) return false;
                used.add(key);
            }
        }
    }
    return true;
}
