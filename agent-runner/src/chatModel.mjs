// Modelo da sessão em chat. Troca na hora pelo SDK (setModel), fica no
// state (a tela mostra) e no spawnArgs (rewind/resume voltam nele). Vazio
// = o padrão da conta. Função pura sobre a `entry` do chatRegistry, pra dar
// teste sem o SDK.

export async function changeModel(entry, model, patchState) {
    const value = model || null;
    await entry.query.setModel(value ?? undefined);
    entry.spawnArgs.model = value ?? undefined;
    patchState(entry, { model: value });
    return value;
}

/**
 * Modelos que o Claude Code oferece à conta desta sessão (init.models): o
 * Cockpit mostra em Configurações com a versão de hoje ("Sonnet 5.5"), e
 * família nova aparece sozinha. null = ainda não carregou.
 */
export function listModels(entry) {
    // models chega junto com ready (loadMeta): vazio = ainda carregando.
    const models = entry?.state?.models;
    if (!models?.length) return null;
    return models.map(({ value, resolvedModel, displayName, description }) => ({ value, resolvedModel, displayName, description }));
}
