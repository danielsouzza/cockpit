// Uso da conta nas janelas de 5h e semanal (o Claude Code manda no
// rate_limit_event; o mesmo que o painel de uso da extensão do VSCode).
// usage: { five_hour?: {utilization, resets_at}, seven_day?: {...} } | null
const LABELS = { five_hour: '5h', seven_day: 'semana' };

const when = (epoch, name) => {
    const date = new Date(epoch * 1000);
    return name === 'five_hour'
        ? date.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })
        : date.toLocaleDateString('pt-BR', { weekday: 'short', day: '2-digit' });
};

export default function AccountUsage({ usage }) {
    const windows = Object.entries(LABELS).filter(([name]) => usage?.[name]);
    if (windows.length === 0) return null;

    return (
        <span className="muted truncate-1" style={{ fontSize: '12px' }} title="Uso das janelas de limite da conta. Perto do fim, as conversas grandes compactam antes da troca de conta.">
            {windows
                .map(([name, label]) => `${label}: ${Math.round(usage[name].utilization * 100)}% (volta ${when(usage[name].resets_at, name)})`)
                .join(' · ')}
        </span>
    );
}
