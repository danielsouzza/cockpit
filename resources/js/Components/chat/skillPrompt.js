export function skillPrompt(value, skills) {
    if (!skills.length || value.startsWith('/')) return value;
    const intro = skills.length === 1 ? 'Use a skill abaixo' : 'Use as skills abaixo';
    const sections = skills.map(({ name, instructions }) => `## Skill: ${name}\n\n${instructions}`);
    return [`${intro} para este pedido.`, ...sections, '## Pedido', value].join('\n\n');
}
