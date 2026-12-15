<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 240);
            $table->longText('instructions');
            $table->timestamps();
        });

        $now = now();
        DB::table('skills')->insert([
            [
                'name' => 'Front-end',
                'description' => 'Projete e implemente interfaces acessíveis, responsivas e coerentes com o produto.',
                'instructions' => "## Antes de implementar\nInspecione os fluxos existentes, os componentes compartilhados e os estados de carregamento, vazio e erro. Confirme qual ação a tela precisa facilitar.\n\n## Implementação\nReutilize os componentes e tokens de design do projeto. Garanta navegação por teclado, foco visível, rótulos acessíveis e layout responsivo. Evite texto redundante e dependências desnecessárias.\n\n## Validação\nExercite o fluxo principal e os estados de falha em telas pequenas e grandes. Relate o que foi verificado e o que ficou pendente.",
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Engenharia de software',
                'description' => 'Investigue o problema e entregue mudanças compatíveis, verificáveis e fáceis de manter.',
                'instructions' => "## Diagnóstico\nIdentifique o comportamento esperado, a entrada real do fluxo e as restrições do projeto. Examine a implementação e a cobertura existente antes de escolher a abordagem.\n\n## Implementação\nFaça a menor mudança que resolva a causa. Preserve contratos e dados existentes. Considere falhas parciais, concorrência e tentativas repetidas quando forem relevantes.\n\n## Validação\nExecute verificações proporcionais ao risco. Informe o resultado, decisões que afetam o usuário e limitações verificadas.",
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Segurança defensiva',
                'description' => 'Revise código e configuração em busca de riscos e proponha correções verificáveis.',
                'instructions' => "## Escopo\nRevise os arquivos autorizados para a tarefa. Identifique ativos, limites de confiança e entradas externas.\n\n## Revisão\nVerifique autorização, validação de entradas, isolamento, gestão de segredos e tratamento de dados sensíveis. Descreva cada achado com localização, impacto, evidência no código e correção sugerida.\n\n## Validação\nPriorize testes defensivos e confirme que as correções preservam o fluxo legítimo.",
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('skills');
    }
};
