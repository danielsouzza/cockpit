export function codexModes(assistant, presets) {
    const modes = ["default"];
    if (presets.some(({ mode }) => mode === "plan")) modes.push("plan");
    if (!assistant) modes.push("autoFull");
    return modes;
}

export function codexTurnOptions({ modes, model, effort }, requested) {
    const mode = modes.includes(requested) ? requested : "default";
    // Both overrides persist across turns. Reset them together when leaving Auto.
    const options = {};
    if (modes.includes("autoFull")) {
        const full = mode === "autoFull";
        options.approvalPolicy = full ? "never" : "on-request";
        options.sandboxPolicy = full ? { type: "dangerFullAccess" } : {
            type: "workspaceWrite", writableRoots: [], networkAccess: false,
            excludeTmpdirEnvVar: false, excludeSlashTmp: false,
        };
    }
    if (modes.includes("plan")) {
        options.collaborationMode = {
            mode: mode === "plan" ? "plan" : "default",
            settings: { model, reasoning_effort: effort, developer_instructions: null },
        };
    }
    return options;
}
