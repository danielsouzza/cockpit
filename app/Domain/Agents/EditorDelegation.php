<?php

namespace App\Domain\Agents;

use App\Models\Setting;

/**
 * Delegar as edições (Configurações → Projetos): o agente principal do
 * projeto segue no modelo da conta, planejando e investigando, e aplica as
 * edições já decididas por um subagente "editor" num modelo mais barato.
 *
 * Cada chamada do agente principal relê a conversa inteira, então o gasto
 * está nele; o editor começa de um contexto pequeno e só devolve o resumo.
 * O Cockpit manda a definição no spawn (DispatchSessionService) e o runner
 * injeta no chat (opções do SDK) e no terminal (--agents): nada é gravado
 * nos arquivos do projeto. Só vale para sessões abertas depois de ligar.
 */
class EditorDelegation
{
    public const SETTING = 'projects.editor_delegation';

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public static function set(bool $on): void
    {
        Setting::put(self::SETTING, $on);
    }

    /**
     * O que o runner monta no spawn; null = desligada.
     *
     * @return array{name: string, model: string, description: string, prompt: string, instructions: string}|null
     */
    public static function payload(): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return [
            'name' => 'editor',
            'model' => (string) config('cockpit.delegation.model', 'sonnet'),
            'description' => 'Aplica edições de código que já foram decididas (criar, alterar ou apagar arquivos, ajustar testes). Use depois que o plano estiver pronto, passando o plano completo.',
            'prompt' => 'Você aplica edições já decididas por outro agente. Execute exatamente o que recebeu, nos arquivos indicados, sem redesenhar a solução nem ampliar o escopo. Se algo do plano não bater com o código, pare e diga o que não bateu. Ao terminar, devolva só um resumo curto do que mudou, arquivo por arquivo.',
            'instructions' => 'Divisão de trabalho: investigar, decidir e revisar é com você. Para aplicar edições já decididas, use o subagente editor (Agent com subagent_type "editor"), que roda num modelo mais barato. Ele começa do zero e não vê esta conversa: no prompt passe o plano completo (arquivos, o que mudar em cada um, convenções que valem e como saber que ficou pronto). Depois revise o resumo dele e confira o resultado. Edição de uma ou duas linhas, ou que dependa do que você acabou de ler, faça você mesmo.',
        ];
    }
}
