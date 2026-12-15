import { useEffect, useRef, useState } from 'react';
import { Panel } from './Panels';
import { agentNames } from './AgentPicker';

export default function TransferContext({ excerpts, source, agents, onTransfer, onClose }) {
    const [destination, setDestination] = useState(agents[0]);
    const [selected, setSelected] = useState(0);
    const input = useRef(null);

    useEffect(() => {
        input.current?.focus();
        input.current?.select();
    }, [selected]);

    return (
        <div className="cc-overlay">
            <Panel title="Usar contexto de outro agente" onClose={onClose}>
                <form className="stack" style={{ gap: '10px' }} onSubmit={(event) => {
                    event.preventDefault();
                    const element = input.current;
                    const selection = element.value.slice(element.selectionStart, element.selectionEnd);
                    onTransfer(destination, selection.trim() || element.value.trim());
                }}>
                    <label className="stack">Mensagem da conversa
                        <select className="input" value={selected} onChange={(event) => setSelected(Number(event.target.value))}>
                            {excerpts.map(({ id, text }, index) => (
                                <option key={id} value={index}>{text.replace(/\s+/g, ' ').slice(0, 100)}</option>
                            ))}
                        </select>
                    </label>
                    <label className="stack">Trecho de {agentNames[source]}
                        <textarea ref={input} className="input" key={selected} defaultValue={excerpts[selected].text} rows={8} required />
                    </label>
                    <label className="stack">Agente de destino
                        <select className="input" value={destination} onChange={(event) => setDestination(event.target.value)}>
                            {agents.map((agent) => <option key={agent} value={agent}>{agentNames[agent]}</option>)}
                        </select>
                    </label>
                    <div><button type="submit" className="btn btn-primary btn-sm">Revisar no campo de mensagem</button></div>
                </form>
            </Panel>
        </div>
    );
}
