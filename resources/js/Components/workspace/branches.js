// Branch local que uma ref representa: ela mesma se for local, senão a
// remota sem o remoto ("origin/feat/x" → "feat/x").
export function localName(baseBranches, ref) {
    return (baseBranches?.local ?? []).includes(ref) ? ref : ref.slice(ref.indexOf('/') + 1);
}

// Locais + remotas que ainda não têm local (senão seria a mesma branch duas vezes).
export function branchOptions(baseBranches) {
    const local = baseBranches?.local ?? [];
    return (baseBranches?.all ?? []).filter((b) => local.includes(b) || !local.includes(localName(baseBranches, b)));
}
