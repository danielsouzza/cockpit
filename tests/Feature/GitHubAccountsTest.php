<?php

use App\Domain\Integrations\Services\GitHubClient;
use App\Domain\Projects\Provisioning\ProjectProvisioner;
use App\Domain\Projects\Services\PullRequestService;
use App\Models\AgentSession;
use App\Models\Integration;
use App\Models\Project;
use App\Models\ProjectProvision;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Duas contas: "eu" (pessoal) e "firma". Cada token enxerga os próprios
// repos e owners; acme/shared as duas enxergam.
const GH_LOGINS = ['tok-eu' => 'eu', 'tok-firma' => 'firma', 'tok-eu-2' => 'eu'];
const GH_REPOS = ['tok-eu' => ['eu/site', 'acme/shared'], 'tok-eu-2' => ['eu/site', 'acme/shared'], 'tok-firma' => ['acme/api', 'acme/shared']];
const GH_ORGS = ['tok-eu' => [], 'tok-eu-2' => [], 'tok-firma' => ['acme']];

function ghToken($request): ?string
{
    return str_starts_with($request->header('Authorization')[0] ?? '', 'Bearer ')
        ? substr($request->header('Authorization')[0], 7)
        : null;
}

beforeEach(function () {
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.github_token_dir' => $this->tokenDir = sys_get_temp_dir().'/gh-'.uniqid(),
    ]);
    // `origin` por pasta de projeto (padrão: repo da firma, com alias SSH).
    $this->remotes = [];
    Process::fake(function ($process) {
        $command = json_encode($process->command);

        return match (true) {
            str_contains($command, 'get-url') => Process::result(($this->remotes[$process->path] ?? 'git@github.com-corp:acme/api.git')."\n"),
            str_contains($command, 'show-current') => Process::result("feat/x\n"),
            default => Process::result(''),
        };
    });
    $this->live = [];
    $this->created = [];
    Http::fake(function ($request) {
        $url = $request->url();
        $token = ghToken($request);

        return match (true) {
            str_ends_with($url, '/sessions') => Http::response(['live' => $this->live]),
            str_starts_with($url, 'http://runner') => Http::response(['status' => 'spawned']),
            // Token desconhecido (revogado, expirado): 401 em qualquer rota.
            str_starts_with($url, 'https://api.github.com') && ! isset(GH_LOGINS[$token]) => Http::response(['message' => 'Bad credentials'], 401),
            $url === 'https://api.github.com/user' => isset(GH_LOGINS[$token])
                ? Http::response(['login' => GH_LOGINS[$token]])
                : Http::response(['message' => 'Bad credentials'], 401),
            str_starts_with($url, 'https://api.github.com/user/orgs') => Http::response(array_map(fn ($o) => ['login' => $o], GH_ORGS[$token] ?? [])),
            str_starts_with($url, 'https://api.github.com/user/repos') && $request->method() === 'GET' => Http::response(array_map(fn ($r) => [
                'full_name' => $r, 'private' => true, 'default_branch' => 'main', 'description' => null, 'ssh_url' => "git@github.com:{$r}.git", 'pushed_at' => null,
            ], GH_REPOS[$token] ?? [])),
            str_starts_with($url, 'https://api.github.com/orgs/acme/repos') => tap(Http::response(['full_name' => 'acme/novo', 'ssh_url' => 'git@github.com:acme/novo.git', 'clone_url' => 'https://github.com/acme/novo.git'], 201), fn () => $this->created[] = $token),
            (bool) preg_match('~/repos/([^/]+/[^/?]+)(\?|$)~', $url, $m) => in_array($m[1], GH_REPOS[$token] ?? [], true)
                ? Http::response(['full_name' => $m[1], 'default_branch' => 'main'])
                : Http::response(['message' => 'Not Found'], 404),
            str_contains($url, '/pulls') => Http::response([]),
            str_contains($url, '/collaborators') => Http::response([]),
            default => Http::response([]),
        };
    });
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
});

afterEach(function () {
    @unlink("{$this->tokenDir}/token");
    @rmdir($this->tokenDir);
});

function connectGitHub($test, string $token, string $name = 'GitHub')
{
    return $test->post(route('integrations.store'), ['driver' => 'github', 'name' => $name, 'token' => $token]);
}

it('conecta duas contas do GitHub e o mesmo login só atualiza o token', function () {
    connectGitHub($this, 'tok-eu')->assertSessionHasNoErrors();
    connectGitHub($this, 'tok-firma')->assertSessionHasNoErrors();
    connectGitHub($this, 'tok-eu-2')->assertSessionHasNoErrors();

    $accounts = Integration::where('driver', 'github')->orderBy('id')->get();

    expect($accounts)->toHaveCount(2)
        ->and($accounts->pluck('external_user_id')->all())->toBe(['eu', 'firma'])
        ->and($accounts[0]->credentials)->toBe('tok-eu-2');
});

it('token recusado não grava conta', function () {
    connectGitHub($this, 'tok-invalido')->assertSessionHasErrors('token');

    expect(Integration::where('driver', 'github')->count())->toBe(0);
});

it('o editor fica com a conta padrão (a primeira) ao adicionar outra', function () {
    connectGitHub($this, 'tok-eu');
    connectGitHub($this, 'tok-firma');

    expect(file_get_contents("{$this->tokenDir}/token"))->toBe('tok-eu');
});

it('desconectar a padrão passa o editor para a próxima conta', function () {
    connectGitHub($this, 'tok-eu');
    connectGitHub($this, 'tok-firma');
    $eu = Integration::where('external_user_id', 'eu')->first();

    $this->delete(route('integrations.destroy', $eu))->assertSessionHasNoErrors();

    expect(Integration::where('driver', 'github')->pluck('external_user_id')->all())->toBe(['firma'])
        ->and(file_get_contents("{$this->tokenDir}/token"))->toBe('tok-firma');
});

it('spawn manda o token da conta do projeto, senão o da padrão', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    $this->post(route('sessions.start', $this->project));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['github_token'] === 'tok-eu');

    $this->project->update(['github_integration_id' => $firma->id]);
    $this->post(route('sessions.start', $this->project));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['github_token'] === 'tok-firma');
});

it('spawn manda todas as contas, com a do projeto como ativa', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $all = [['login' => 'eu', 'token' => 'tok-eu'], ['login' => 'firma', 'token' => 'tok-firma']];
    $sent = fn ($login) => Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['github_accounts'] === $all && $r['github_login'] === $login);

    $this->post(route('sessions.start', $this->project));
    $sent('eu');

    $this->project->update(['github_integration_id' => $firma->id]);
    $this->post(route('sessions.start', $this->project));
    $sent('firma');
});

it('spawn sem GitHub conectado manda token nulo', function () {
    $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    $this->post(route('sessions.start', $this->project));

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && array_key_exists('github_token', $r->data()) && $r['github_token'] === null && $r['github_accounts'] === [] && $r['github_login'] === null);
});

it('instância sem conta herda a conta do GitHub do projeto principal', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->update(['github_integration_id' => $firma->id]);
    $instance = Project::create(['name' => 'Loja — x', 'slug' => 'loja-x', 'path' => '/tmp/lx-'.uniqid(), 'parent_project_id' => $this->project->id, 'is_worktree' => true]);

    expect($instance->githubAccount()->id)->toBe($firma->id);
});

it('trocar a conta do GitHub com terminal ocioso sobe de novo com o token novo', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
    $this->live = [(string) $session->id];

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $firma->id])
        ->assertOk()->assertJsonPath('result', 'switched');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$session->id}/spawn") && $r['restart'] === true && $r['github_token'] === 'tok-firma');
});

it('trocar a conta do GitHub respondendo pede confirmação', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING]);
    $this->live = [(string) $session->id];

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $firma->id])
        ->assertStatus(409)->assertJsonPath('result', 'busy');
    expect($this->project->fresh()->github_integration_id)->toBeNull();

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $firma->id, 'force' => true])
        ->assertOk()->assertJsonPath('result', 'switched');
});

it('sem terminal aberto só grava a conta do GitHub', function () {
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $firma->id])
        ->assertOk()->assertJsonPath('result', 'saved');

    expect($this->project->fresh()->github_integration_id)->toBe($firma->id);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('lista repos e owners de todas as contas e acha a conta de cada repo', function () {
    $eu = Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $github = app(GitHubClient::class);

    expect(collect($github->repositories())->pluck('full_name')->all())->toEqualCanonicalizing(['acme/api', 'acme/shared', 'eu/site'])
        ->and($github->owners())->toEqualCanonicalizing(['eu', 'firma', 'acme'])
        ->and($github->accountForRepository('acme/api')->id)->toBe($firma->id)
        ->and($github->accountForRepository('eu/site')->id)->toBe($eu->id)
        ->and($github->accountForOwner('acme')->id)->toBe($firma->id);
});

it('cria repo na org com a conta que é dona dela', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    app(GitHubClient::class)->createRepository('acme', 'novo', true);

    expect($this->created)->toBe(['tok-firma']);
});

it('clonar repo privado usa o token da conta que enxerga o repo', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    [, $env] = app(GitHubClient::class)->cloneSpec('acme/api');

    expect($env['GIT_CONFIG_VALUE_0'])->toBe('AUTHORIZATION: basic '.base64_encode('x-access-token:tok-firma'));
});

it('PR usa a conta do projeto e aceita remote com alias de host SSH', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->update(['github_integration_id' => $firma->id]);

    app(PullRequestService::class)->context($this->project);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/repos/acme/api') && ghToken($r) === 'tok-firma');
});

it('parse aceita alias de host SSH (github.com-corp)', function () {
    expect(GitHubClient::parse('git@github.com-corp:acme/api.git'))->toBe(['acme', 'api']);
});

it('origin do clone: SSH com alias fica como veio; conta padrão vai por SSH; outra conta por https', function () {
    $eu = Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    expect(ProjectProvisioner::originFor('git@github.com-corp:acme/api.git', $firma))->toBe('git@github.com-corp:acme/api.git')
        ->and(ProjectProvisioner::originFor('ssh://git@github.com/eu/site.git', $eu))->toBe('ssh://git@github.com/eu/site.git')
        ->and(ProjectProvisioner::originFor('eu/site', $eu))->toBe('git@github.com:eu/site.git')
        ->and(ProjectProvisioner::originFor('https://github.com/acme/api', $firma))->toBe('https://github.com/acme/api.git')
        ->and(ProjectProvisioner::originFor('acme/api', null))->toBe('git@github.com:acme/api.git');
});

it('conectar a segunda conta fixa os projetos cujo repo só ela enxerga', function () {
    $site = Project::create(['name' => 'Site', 'slug' => 'site', 'path' => '/tmp/site-'.uniqid()]);
    $api = Project::create(['name' => 'Api', 'slug' => 'api', 'path' => '/tmp/api-'.uniqid()]);
    $this->remotes[$site->path] = 'git@github.com:eu/site.git';
    $this->remotes[$api->path] = 'https://github.com/acme/api.git';

    connectGitHub($this, 'tok-eu');
    connectGitHub($this, 'tok-firma')->assertSessionHasNoErrors();
    $firma = Integration::where('external_user_id', 'firma')->first();

    expect($site->fresh()->github_integration_id)->toBeNull()
        ->and($api->fresh()->github_integration_id)->toBe($firma->id);
});

it('espaço monorepo é fixado pelo primeiro repositório do GitHub de dentro', function () {
    $root = sys_get_temp_dir().'/mono-'.uniqid();
    foreach (['a-docs', 'b-api', 'c-site'] as $repo) {
        mkdir("{$root}/{$repo}/.git", 0777, true);
    }
    $mono = Project::create(['name' => 'Mono', 'slug' => 'mono', 'path' => $root]);
    // Raiz sem .git: o git nem roda lá (responderia por um repo de fora).
    $this->remotes[$root] = 'git@github.com:eu/site.git';
    $this->remotes["{$root}/a-docs"] = 'git@gitlab.com:acme/docs.git';
    $this->remotes["{$root}/b-api"] = 'git@github.com-corp:acme/api.git';
    $this->remotes["{$root}/c-site"] = 'git@github.com:eu/site.git';
    $this->remotes[$this->project->path] = '';

    connectGitHub($this, 'tok-eu');
    connectGitHub($this, 'tok-firma')->assertSessionHasNoErrors();

    expect($mono->fresh()->github_integration_id)->toBe(Integration::where('external_user_id', 'firma')->value('id'));
    Process::assertNotRan(fn ($p) => $p->path === $root && str_contains(json_encode($p->command), 'get-url'));
    exec('rm -rf '.escapeshellarg($root));
});

it('PR sem acesso pela conta do projeto troca para a conta que enxerga o repo e fixa', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    $context = app(PullRequestService::class)->context($this->project);

    expect($this->project->fresh()->github_integration_id)->toBe($firma->id)
        ->and($context['account'])->toBe('firma');
});

it('token revogado numa conta não derruba a lista de repos e owners das outras', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    Integration::create(['driver' => 'github', 'name' => 'Velha', 'credentials' => 'tok-revogado', 'external_user_id' => 'velha']);
    $github = app(GitHubClient::class);

    expect(collect($github->repositories())->pluck('full_name')->all())->toEqualCanonicalizing(['eu/site', 'acme/shared'])
        ->and($github->owners())->toBe(['eu'])
        ->and($github->accountForOwner('eu')->external_user_id)->toBe('eu');
});

it('tornar padrão troca a conta do editor e a de projetos sem conta', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    $this->post(route('integrations.default', $firma))->assertSessionHasNoErrors();

    expect(Integration::defaultGitHub()->id)->toBe($firma->id)
        ->and(file_get_contents("{$this->tokenDir}/token"))->toBe('tok-firma');
    $this->post(route('sessions.start', $this->project));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['github_token'] === 'tok-firma');
});

it('integrações mostra quantos espaços usam cada conta', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $this->project->update(['github_integration_id' => $firma->id]);

    $this->get(route('integrations.index'))->assertInertia(fn ($page) => $page
        ->where('githubAccounts.0.projects_count', 0)
        ->where('githubAccounts.1.projects_count', 1));
});

it('trocar a conta do projeto principal reinicia a instância ociosa que herda', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $instance = Project::create(['name' => 'Loja — x', 'slug' => 'loja-x', 'path' => '/tmp/lx-'.uniqid(), 'parent_project_id' => $this->project->id, 'is_worktree' => true]);
    $session = $instance->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
    $this->live = [(string) $session->id];

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $firma->id])->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$session->id}/spawn") && $r['restart'] === true && $r['github_token'] === 'tok-firma');
});

it('fixar a mesma conta que já vale não reinicia o terminal', function () {
    $eu = Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
    $this->live = [(string) $session->id];

    $this->putJson(route('projects.github-account', $this->project), ['account_id' => $eu->id])
        ->assertOk()->assertJsonPath('result', 'saved');

    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('parse aceita alias de host SCP que começa com github (git@github-trabalho:)', function () {
    expect(GitHubClient::parse('git@github-trabalho:acme/api.git'))->toBe(['acme', 'api'])
        ->and(GitHubClient::parse('git@gitlab.com:acme/api.git'))->toBeNull();
});

it('novo espaço filtra os repositórios por conta e marca a conta de cada um', function () {
    $eu = Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    $onlyFirma = collect($this->getJson(route('github.repositories', ['account' => $firma->id]))->assertOk()->json('repositories'));
    $all = collect($this->getJson(route('github.repositories'))->json('repositories'))->keyBy('full_name');

    expect($onlyFirma->pluck('full_name')->all())->toEqualCanonicalizing(['acme/api', 'acme/shared'])
        ->and($onlyFirma->pluck('account')->unique()->all())->toBe(['firma'])
        ->and($all->keys()->all())->toEqualCanonicalizing(['acme/api', 'acme/shared', 'eu/site'])
        ->and($all['acme/api']['account_id'])->toBe($firma->id)
        ->and($all['eu/site']['account_id'])->toBe($eu->id)
        ->and($all['acme/shared']['account'])->toBe('eu'); // as duas enxergam: fica a padrão
});

it('filtro com id que não é conta do GitHub lista todas', function () {
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $clickup = Integration::create(['driver' => 'clickup', 'name' => 'ClickUp', 'credentials' => 'pk_x']);

    $repos = $this->getJson(route('github.repositories', ['account' => $clickup->id]))->json('repositories');

    expect(collect($repos)->pluck('full_name')->all())->toEqualCanonicalizing(['acme/api', 'acme/shared', 'eu/site']);
});

it('clonar guarda a conta escolhida no filtro', function () {
    Bus::fake();
    config(['cockpit.projects_dir' => sys_get_temp_dir().'/projetos-'.uniqid()]);
    Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);

    $this->post(route('projects.new.store'), [
        'source' => 'github', 'repository' => 'acme/shared', 'name' => 'Shared', 'folder' => 'shared',
        'database' => 'none', 'github_account' => $firma->id,
    ])->assertSessionHasNoErrors();

    expect(ProjectProvision::latest('id')->first()->option('github.account'))->toBe($firma->id);
});

it('enfileira clone com Claude quando o Compose não tem entrada detectada', function () {
    Bus::fake();
    config(['cockpit.projects_dir' => sys_get_temp_dir().'/projetos-'.uniqid()]);
    $data = [
        'source' => 'github', 'repository' => 'acme/app', 'name' => 'App', 'folder' => 'app',
        'database' => 'none', 'runtime' => 'compose', 'compose_file' => 'docker-compose.yaml',
    ];

    $this->post(route('projects.new.store'), [...$data, 'claude' => false])
        ->assertSessionHasErrors(['web_service', 'web_port']);

    $this->post(route('projects.new.store'), [...$data, 'claude' => true])
        ->assertSessionHasNoErrors()->assertRedirect();

    $provision = ProjectProvision::sole();
    expect($provision->option('claude'))->toBeTrue()
        ->and($provision->option('compose'))->toBeNull();
});

it('conta do clone: a escolhida no filtro vence; sem escolha, a que enxerga o repo', function () {
    $eu = Integration::create(['driver' => 'github', 'name' => 'Eu', 'credentials' => 'tok-eu', 'external_user_id' => 'eu']);
    $firma = Integration::create(['driver' => 'github', 'name' => 'Firma', 'credentials' => 'tok-firma', 'external_user_id' => 'firma']);
    $provision = fn (?int $account) => ProjectProvision::create([
        'source' => 'github', 'repository' => 'acme/shared', 'name' => 'Shared', 'slug' => 'shared-'.uniqid(), 'path' => '/tmp/shared-'.uniqid(),
        'options' => ['github' => ['account' => $account]],
    ]);
    $provisioner = app(ProjectProvisioner::class);

    expect($provisioner->cloneAccount($provision($firma->id))->id)->toBe($firma->id)
        ->and($provisioner->cloneAccount($provision(null))->id)->toBe($eu->id);
});
