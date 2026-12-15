import * as Popover from '@radix-ui/react-popover';
import { IconCheck } from './icons';

export const agentNames = { claude: 'Claude', opencode: 'OpenCode', codex: 'Codex' };

export default function AgentPicker({ current, agents, onChange }) {
    return (
        <Popover.Root>
            <Popover.Trigger asChild>
                <button type="button" className="cc-chip" aria-label={`Agente do chat: ${agentNames[current]}`}>
                    {agentNames[current]}
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content className="cc-pop" side="top" align="start" sideOffset={8}>
                    <div className="cc-pop-title">Agente</div>
                    {agents.map((agent) => (
                        <Popover.Close asChild key={agent}>
                            <button type="button" className="cc-pop-item cc-pop-rich" onClick={() => agent !== current && onChange(agent)}>
                                {agentNames[agent]} {agent === current && <IconCheck size={15} />}
                            </button>
                        </Popover.Close>
                    ))}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
