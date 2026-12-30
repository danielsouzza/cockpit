import ChatView from '@/Components/chat/ChatView';

/**
 * A sessão do `claude` de um projeto, no chat do Cockpit (Components/chat).
 * O agent-runner sobe toda sessão em modo chat (sessionUi.mjs).
 */
export default function AgentView({ wsBase, sessionId, hookToken, onNotRunning, onExit, onReady, onDisconnected, project, claudeAccounts, claudeAccount, onAccountSwitched, onContext, initialText, onDraftChange, agentPicker, onMeta, versioned = false }) {
    return (
        <ChatView
            wsUrl={`${wsBase}/ws/chat/${versioned ? 'v1/claude/' : ''}${sessionId}?token=${hookToken}`}
            dictateUrl={`${wsBase}/ws/dictate/${sessionId}?token=${hookToken}&language=pt`}
            onNotRunning={onNotRunning}
            onExit={onExit}
            onReady={onReady}
            onDisconnected={onDisconnected}
            project={project}
            onContext={onContext}
            agentPicker={agentPicker}
            initialText={initialText}
            onDraftChange={onDraftChange}
            claudeAccounts={claudeAccounts}
            claudeAccount={claudeAccount}
            onAccountSwitched={onAccountSwitched}
            onMeta={onMeta}
        />
    );
}
