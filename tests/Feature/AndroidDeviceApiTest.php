<?php

use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Models\Project;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// Ferramentas android_* (MCP cockpit → /api/setup/android/*) e a barra do
// preview: tudo vira `docker compose exec` nos serviços do override.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.infra.network' => 'proxy']);

    $this->dir = sys_get_temp_dir().'/cockpit-android-'.uniqid();
    File::ensureDirectoryExists("{$this->dir}/app");
    file_put_contents("{$this->dir}/settings.gradle.kts", 'include(":app")');
    file_put_contents("{$this->dir}/app/build.gradle.kts", "plugins { id(\"com.android.application\") }\nandroid { defaultConfig { applicationId = \"com.example.demo\" } }");
    $this->project = Project::create(['name' => 'Demo', 'slug' => 'demo', 'path' => $this->dir, 'stack' => 'android',
        'android_device' => ['api' => 34, 'width' => 1080, 'height' => 2400, 'density' => 420]]);

    $this->commands = [];
    $this->outputs = []; // trecho do comando => saída
    Process::fake(function (PendingProcess $process) {
        $command = implode(' ', (array) $process->command);
        $this->commands[] = $command;
        // System image ainda não baixada (AndroidImages::ensureSystemImage).
        if (str_contains($command, 'system.img')) {
            return Process::result('', '', 1);
        }
        foreach ($this->outputs as $needle => $output) {
            if (str_contains($command, $needle)) {
                return Process::result($output);
            }
        }

        return Process::result('');
    });
});

afterEach(fn () => File::deleteDirectory($this->dir));

function androidApi(string $endpoint, array $data = [])
{
    return test()->withToken('secret')->postJson("/api/setup/android/{$endpoint}", ['path' => test()->dir, ...$data]);
}

it('diz o stack pro MCP escolher as ferramentas', function () {
    $this->withToken('secret')->getJson('/api/setup/stack?path='.$this->dir)->assertExactJson(['stack' => 'android']);
});

it('recusa ferramenta android em projeto não configurado como Android', function () {
    $this->project->update(['stack' => null]);

    androidApi('snapshot')->assertStatus(422)->assertJsonPath('message', 'Demo não está configurado como Android — use configurar_android.');
});

it('snapshot lê a tela e tocar por ref usa o centro do elemento', function () {
    $this->outputs['uiautomator dump'] = "UI hierchary dumped to: /sdcard/cockpit-ui.xml\n".file_get_contents(base_path('tests/Fixtures/android/ui-login.xml'));

    androidApi('snapshot')->assertOk()->assertJsonPath('snapshot', fn ($text) => str_contains($text, '[ref=3] Button "Entrar"'));
    androidApi('tap', ['ref' => 3])->assertOk();

    expect(end($this->commands))->toContain('docker compose exec -T emulator adb shell input tap 540 543');
});

it('tocar numa ref que não existe pede snapshot de novo', function () {
    androidApi('tap', ['ref' => 9])->assertStatus(422)->assertJsonPath('message', 'ref=9 não existe (a tela mudou?) — tire um snapshot de novo.');
});

it('rodar compila no build, instala e abre o app no emulador', function () {
    $this->outputs['getprop sys.boot_completed'] = "1\n";
    $this->outputs['assembleDebug'] = "BUILD SUCCESSFUL in 12s\n";

    androidApi('run')->assertOk()->assertJsonPath('ok', true);

    $commands = implode("\n", $this->commands);
    expect($commands)
        ->toContain('docker compose exec -T build sh ./gradlew :app:assembleDebug --console=plain')
        ->toContain('adb install -r -t')
        ->toContain('adb shell monkey -p com.example.demo -c android.intent.category.LAUNCHER 1');
});

it('rodar com build quebrado devolve o erro e não instala', function () {
    Process::fake(fn (PendingProcess $p) => str_contains(implode(' ', (array) $p->command), 'assembleDebug')
        ? Process::result("e: MainActivity.kt:3 Unresolved reference: Foo\n* What went wrong:\nCompilation error", exitCode: 1)
        : Process::result(''));

    androidApi('run')->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('output', fn ($out) => str_contains($out, 'Unresolved reference: Foo'));
});

it('print devolve o PNG em base64', function () {
    $this->outputs['screencap'] = "\x89PNG fake";

    androidApi('screenshot')->assertOk()->assertJsonPath('png', fn ($png) => str_starts_with(base64_decode($png), "\x89PNG fake"));
});

it('barra do preview: teclas do aparelho e 404 fora de projeto Android', function () {
    $this->postJson(route('projects.android', [$this->project, 'back']))->assertOk();
    expect(end($this->commands))->toContain('adb shell input keyevent KEYCODE_BACK');

    $this->project->update(['stack' => null]);
    $this->postJson(route('projects.android', [$this->project, 'back']))->assertNotFound();
});

it('configurar_android grava o override e marca o projeto', function () {
    $this->project->update(['stack' => null]);

    androidApi('configure')->assertOk();

    expect(file_get_contents("{$this->dir}/docker-compose.override.yml"))->toContain('/dev/kvm:/dev/kvm')
        ->and(file_get_contents("{$this->dir}/.env"))->toContain('COMPOSE_FILE=docker-compose.override.yml')
        ->and($this->project->fresh()->stack)->toBe('android')
        ->and(implode("\n", $this->commands))->toContain('docker volume create cockpit-gradle');
});

it('configurar_android recusa pasta que não é Android nativo', function () {
    File::delete("{$this->dir}/settings.gradle.kts");

    androidApi('configure')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Não parece Android nativo'));
});

it('status do MCP mostra o Android detectado e o stack', function () {
    $this->withToken('secret')->getJson('/api/setup/status?path='.$this->dir)
        ->assertOk()
        ->assertJsonPath('stack', 'android')
        ->assertJsonPath('detected.android.application_id', 'com.example.demo')
        ->assertJsonPath('detected.node', null);
});

it('recusa instância (worktree) de projeto Android', function () {
    expect(fn () => app(WorktreeInstanceService::class)->create($this->project, 'outra'))
        ->toThrow(RuntimeException::class, 'Instância de projeto Android ainda não é suportada: o emulador é um só por projeto.');
});

it('status da barra traz o tamanho da tela na orientação atual', function () {
    $this->outputs['ps --status running'] = "abc123\n";
    $this->outputs['getprop sys.boot_completed'] = "1\n";
    $this->outputs['dumpsys window displays'] = "  init=1080x2400 420dpi base=1080x2400 cur=2400x1080 app=2400x1036\n";

    $this->postJson(route('projects.android', [$this->project, 'status']))
        ->assertOk()
        ->assertJson(['running' => true, 'booted' => true, 'screen' => ['width' => 2400, 'height' => 1080]]);
});

it('status avisa quando o emulador caiu', function () {
    $this->postJson(route('projects.android', [$this->project, 'status']))
        ->assertOk()
        ->assertJson(['running' => false, 'booted' => false, 'screen' => null]);
});

it('projeto sem emulador: status diz que não foi criado e as ferramentas pedem a tela', function () {
    $this->project->update(['android_device' => null]);

    $this->postJson(route('projects.android', [$this->project, 'status']))
        ->assertOk()->assertJson(['created' => false, 'running' => false]);
    androidApi('snapshot')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Emulador ainda não criado'));
    androidApi('run')->assertStatus(200)->assertJsonPath('ok', false)->assertJsonPath('output', fn ($o) => str_contains($o, 'emulador ainda não foi criado'));

    expect(implode("\n", $this->commands))->not->toContain('exec -T emulator');
});

it('a tela definida no preview cria o emulador do projeto no override', function () {
    $this->project->update(['android_device' => null]);
    androidApi('configure')->assertOk();
    expect(file_get_contents("{$this->dir}/docker-compose.override.yml"))->not->toContain('emulator:');

    $this->postJson(route('projects.android.device', $this->project), ['api' => 30, 'width' => 1080, 'height' => 1920, 'density' => 240])
        ->assertOk()
        ->assertJsonPath('device', ['api' => 30, 'width' => 1080, 'height' => 1920, 'density' => 240]);

    $override = file_get_contents("{$this->dir}/docker-compose.override.yml");
    expect($override)->toContain('  emulator:')->toContain('EMULATOR_API: "30"')->toContain('- cockpit-android-sdk:/opt/shared-sdk:ro')
        ->and(implode("\n", $this->commands))->toContain('system-images;android-30;google_apis;x86_64')
        ->and($override)->toContain('EMULATOR_WIDTH: "1080"')->toContain('EMULATOR_HEIGHT: "1920"')->toContain('EMULATOR_DENSITY: "240"')
        ->and(implode("\n", $this->commands))->toContain('docker compose up -d');
});

it('API: só as que o emulador tem, não abaixo do minSdk, e sem dizer usa a compileSdk do app', function () {
    file_put_contents("{$this->dir}/app/build.gradle.kts", "plugins { id(\"com.android.application\") }\nandroid { compileSdk = 33\n defaultConfig { applicationId = \"com.example.demo\"\n minSdk = 26 } }");
    $device = route('projects.android.device', $this->project);

    $this->postJson($device, ['api' => 27, 'width' => 1080, 'height' => 1920, 'density' => 240])->assertJsonValidationErrors(['api']);
    $this->postJson($device, ['api' => 25, 'width' => 1080, 'height' => 1920, 'density' => 240])
        ->assertStatus(422)->assertJsonPath('message', 'API 25 é menor que o minSdk 26 do app — o APK não instala.');
    $this->postJson($device, ['width' => 1080, 'height' => 1920, 'density' => 240])->assertOk()->assertJsonPath('device.api', 33);
});

it('a tela exige largura, altura e dpi', function () {
    $this->postJson(route('projects.android.device', $this->project), ['width' => 768])
        ->assertJsonValidationErrors(['height', 'density']);
    androidApi('configure', ['width' => 768])->assertJsonValidationErrors(['height', 'density']);
});

it('reconfigurar mantém a tela; configurar_android com os três troca', function () {
    androidApi('configure')->assertOk();
    expect(file_get_contents("{$this->dir}/docker-compose.override.yml"))->toContain('EMULATOR_HEIGHT: "2400"');

    androidApi('configure', ['api' => 35, 'width' => 1600, 'height' => 2560, 'density' => 320])->assertOk();
    androidApi('configure')->assertOk();

    expect(file_get_contents("{$this->dir}/docker-compose.override.yml"))->toContain('EMULATOR_WIDTH: "1600"')->toContain('EMULATOR_API: "35"');
});
