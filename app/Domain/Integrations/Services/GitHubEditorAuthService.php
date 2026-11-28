<?php

namespace App\Domain\Integrations\Services;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Login do GitHub DENTRO do editor embutido (code-server). O fluxo
 * normal do VS Code ("Sign in with GitHub") não funciona no code-server
 * — o OAuth do VS Code é amarrado ao vscode.dev/Microsoft. O que o
 * code-server oferece no lugar: a env GITHUB_TOKEN (ou `github-auth` no
 * config) vira a sessão do provedor de autenticação "github" — é isso
 * que o Source Control / extensão de Pull Requests usam pra criar PR.
 *
 * Env só é lida na subida do processo, então: o token vai pra um
 * arquivo num diretório montado no code-server (o entrypoint dele
 * exporta GITHUB_TOKEN a partir desse arquivo — ver docker-compose.yaml)
 * e o container é reiniciado. Mesmo arquivo sobrevive a um
 * `docker compose up` do host, sem depender do banco estar de pé.
 */
class GitHubEditorAuthService
{
    /**
     * Valida o token e devolve o login — dobra como "quem sou eu",
     * mesmo papel do currentUserId() dos drivers de quadro.
     */
    public function login(string $token): string
    {
        $response = Http::withToken($token)
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->get('https://api.github.com/user');

        if ($response->failed()) {
            throw new RuntimeException($response->json('message') ?? "HTTP {$response->status()}");
        }

        return (string) $response->json('login');
    }

    /**
     * Grava (ou apaga, com null) o token e reinicia o code-server pra
     * ele subir com o GITHUB_TOKEN novo. Reiniciar derruba abas/terminais
     * abertos no editor — o iframe reconecta sozinho.
     */
    public function syncToEditor(?string $token): void
    {
        $dir = config('cockpit.github_token_dir');
        $file = "{$dir}/token";

        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Não consegui criar {$dir}");
        }

        if ($token === null) {
            @unlink($file);
        } else {
            if (file_put_contents($file, $token) === false) {
                throw new RuntimeException("Não consegui gravar {$file}");
            }
            // www-data do container app é uid 1000 — mesmo uid do
            // code-server, então 0600 basta.
            chmod($file, 0600);
        }

        $result = Process::timeout(60)->run(
            SafeSubprocessEnv::wrap(['docker', 'restart', config('cockpit.code_server_container')])
        );

        if ($result->failed()) {
            throw new RuntimeException('Token salvo, mas falhou ao reiniciar o code-server: '.trim($result->errorOutput()));
        }
    }
}
