// Desligar com calma (SIGTERM do Docker a cada reconstrução): fecha cada
// parte na ordem, esperando ela terminar, e só então sai. Sem isso o Node
// morre na hora e a sessão de criptografia em memória não vai pro disco.

/**
 * @param {{steps: Array<[string, () => Promise<unknown>]>, exit: (code: number) => void, log?: {warn?: Function}}} deps
 * @returns {() => Promise<void>} chamar de novo não refaz nada
 */
export function createShutdown({ steps, exit, log = console }) {
    let running = null;
    return () => {
        running ??= (async () => {
            for (const [name, step] of steps) {
                try {
                    await step();
                } catch (e) {
                    log.warn?.(`whatsapp: ao desligar (${name}): ${e.message}`);
                }
            }
            exit(0);
        })();
        return running;
    };
}
