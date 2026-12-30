// O login do WhatsApp em disco, no mesmo formato do `useMultiFileAuthState`
// do Baileys (um JSON por chave; o pareamento atual continua valendo), com
// duas diferenças:
//
// - Gravação atômica: escreve num `.tmp` e renomeia. O do Baileys trunca e
//   escreve; um kill no meio deixava o arquivo cortado.
// - Credencial ilegível não vira login novo em silêncio: o do Baileys lia
//   `null` e criava outro, que pedia QR (e, sem leitura, a sessão apagava
//   tudo). Aqui cai na cópia da última gravação boa (`creds.json.bak`) e,
//   sem ela, é erro.
import fs from "node:fs/promises";
import path from "node:path";
import wa from "libzapitu-rf";

const { BufferJSON, initAuthCreds, proto } = wa;

const CREDS = "creds.json";
const BACKUP = "creds.json.bak";
const TMP = ".tmp";

// Uma gravação por arquivo de cada vez, na ordem pedida (a última vence).
const chains = new Map();
let seq = 0;

function serial(filePath, job) {
    const run = (chains.get(filePath) ?? Promise.resolve()).then(job, job);
    const tail = run.catch(() => {});
    chains.set(filePath, tail);
    tail.then(() => chains.get(filePath) === tail && chains.delete(filePath));
    return run;
}

/** No Windows o rename falha (EPERM/EBUSY) se outro processo estiver lendo: tenta de novo. */
async function rename(from, to, tries = 5) {
    for (let i = 1; ; i += 1) {
        try {
            return await fs.rename(from, to);
        } catch (e) {
            if (i >= tries || !["EPERM", "EBUSY", "EACCES"].includes(e.code)) throw e;
            await new Promise((resolve) => setTimeout(resolve, 20 * i));
        }
    }
}

function writeAtomic(filePath, text) {
    return serial(filePath, async () => {
        const tmp = `${filePath}.${process.pid}.${++seq}${TMP}`;
        try {
            await fs.writeFile(tmp, text);
            await rename(tmp, filePath);
        } catch (e) {
            await fs.rm(tmp, { force: true });
            throw e;
        }
    });
}

function remove(filePath) {
    return serial(filePath, () => fs.rm(filePath, { force: true }));
}

/** `{ok: true, value}`, `{missing: true}` ou `{bad: Error}`. */
async function read(filePath) {
    let text;
    try {
        text = await fs.readFile(filePath, "utf8");
    } catch (e) {
        return e.code === "ENOENT" ? { missing: true } : { bad: e };
    }
    try {
        return { ok: true, value: JSON.parse(text, BufferJSON.reviver) };
    } catch (e) {
        return { bad: e };
    }
}

const fixFileName = (file) => file.replace(/\//g, "__").replace(/:/g, "-");

async function loadCreds(folder, log) {
    const main = await read(path.join(folder, CREDS));
    if (main.ok) return main.value;

    const backup = await read(path.join(folder, BACKUP));
    if (main.missing && backup.missing) return null;
    if (backup.ok) {
        if (main.bad) log.warn?.(`whatsapp: ${CREDS} ilegível (${main.bad.message}); usando a cópia da última gravação boa.`);
        return backup.value;
    }
    throw new Error(`login do WhatsApp ilegível (${CREDS} e ${BACKUP}). Desconecte e leia o QR de novo.`);
}

/**
 * @param {string} folder
 * @param {{log?: {warn?: Function}}} [opts]
 * @returns {Promise<{state: object, saveCreds: () => Promise<void>, hadLogin: boolean}>}
 *   `hadLogin`: já havia um login pareado aqui ao abrir
 */
export async function useAtomicAuthState(folder, { log = console } = {}) {
    await fs.mkdir(folder, { recursive: true });
    // Restos de gravação interrompida: o arquivo de verdade ficou intacto.
    const leftovers = (await fs.readdir(folder)).filter((f) => f.endsWith(TMP));
    await Promise.all(leftovers.map((f) => fs.rm(path.join(folder, f), { force: true })));

    const saved = await loadCreds(folder, log);
    const creds = saved ?? initAuthCreds();
    const file = (name) => path.join(folder, fixFileName(name));

    return {
        hadLogin: Boolean(saved?.me),
        state: {
            creds,
            keys: {
                async get(type, ids) {
                    const data = {};
                    await Promise.all(
                        ids.map(async (id) => {
                            const name = `${type}-${id}.json`;
                            const result = await read(file(name));
                            if (result.bad) log.warn?.(`whatsapp: chave ilegível (${fixFileName(name)}), vale como ausente: ${result.bad.message}`);
                            let value = result.ok ? result.value : null;
                            if (type === "app-state-sync-key" && value) value = proto.Message.AppStateSyncKeyData.fromObject(value);
                            data[id] = value;
                        }),
                    );
                    return data;
                },
                async set(data) {
                    const tasks = [];
                    for (const category in data) {
                        for (const id in data[category]) {
                            const value = data[category][id];
                            const target = file(`${category}-${id}.json`);
                            tasks.push(value ? writeAtomic(target, JSON.stringify(value, BufferJSON.replacer)) : remove(target));
                        }
                    }
                    await Promise.all(tasks);
                },
            },
        },
        async saveCreds() {
            const text = JSON.stringify(creds, BufferJSON.replacer);
            await writeAtomic(path.join(folder, CREDS), text);
            await writeAtomic(path.join(folder, BACKUP), text);
        },
    };
}
