<?php

namespace App\Domain\Projects\Android;

use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\Project;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * O emulador e o build de um projeto Android (ver AndroidStack): o único
 * lugar que roda `adb` e `gradlew`, sempre por `docker compose exec` nos
 * serviços do override. Usado pelas ferramentas android_* do Claude e
 * pelos botões do preview — uma implementação, dois clientes.
 */
class AndroidDevice
{
    /** Teclas por nome (o que o Claude e a barra do preview mandam). */
    public const KEYS = [
        'back' => 'KEYCODE_BACK', 'home' => 'KEYCODE_HOME', 'apps' => 'KEYCODE_APP_SWITCH',
        'enter' => 'KEYCODE_ENTER', 'delete' => 'KEYCODE_DEL', 'tab' => 'KEYCODE_TAB',
        'up' => 'KEYCODE_DPAD_UP', 'down' => 'KEYCODE_DPAD_DOWN', 'left' => 'KEYCODE_DPAD_LEFT', 'right' => 'KEYCODE_DPAD_RIGHT',
        'menu' => 'KEYCODE_MENU', 'power' => 'KEYCODE_POWER', 'volume_up' => 'KEYCODE_VOLUME_UP', 'volume_down' => 'KEYCODE_VOLUME_DOWN',
    ];

    private const REFS_TTL = 600;

    /** O que o projeto constrói: módulo e applicationId detectados. */
    public function app(Project $project): array
    {
        return AndroidStack::detect($project->path)
            ?? throw new RuntimeException("{$project->name} não parece um projeto Android nativo (settings.gradle + módulo com com.android.application).");
    }

    /** Espera o Android terminar de bootar. */
    public function waitBoot(Project $project, ?int $timeout = null): bool
    {
        $timeout ??= (int) config('cockpit.android.boot_timeout');
        $script = 'adb wait-for-device; i=0; until [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d \'\r\')" = "1" ]; do i=$((i+2)); [ $i -ge '.$timeout.' ] && exit 1; sleep 2; done';

        return $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['sh', '-c', $script], $timeout + 30)['ok'];
    }

    /** Container do emulador de pé (ele pode cair sozinho — ver logs). */
    public function emulatorRunning(Project $project): bool
    {
        $result = Process::path($project->path)->timeout(15)
            ->run(SafeSubprocessEnv::wrap(['docker', 'compose', 'ps', '--status', 'running', '--quiet', AndroidStack::EMULATOR_SERVICE]));

        return $result->successful() && trim($result->output()) !== '';
    }

    /**
     * Tamanho da tela já na orientação atual (girado = largura e altura
     * trocadas) — o preview ajusta a largura do painel por ele.
     *
     * @return array{width: int, height: int}|null
     */
    public function screenSize(Project $project): ?array
    {
        $r = $this->adb($project, ['shell', 'dumpsys', 'window', 'displays'], 15);

        if (! $r['ok'] || ! preg_match('/\bcur=(\d+)x(\d+)/', $r['output'], $m)) {
            return null;
        }

        return ['width' => (int) $m[1], 'height' => (int) $m[2]];
    }

    public function booted(Project $project): bool
    {
        $r = $this->adb($project, ['shell', 'getprop', 'sys.boot_completed'], 15);

        return $r['ok'] && trim($r['output']) === '1';
    }

    /**
     * `assembleDebug` do módulo do app. Saída resumida: em erro, as linhas
     * que dizem o que quebrou (não as primeiras 6000 do Gradle).
     *
     * @return array{ok: bool, output: string}
     */
    public function build(Project $project): array
    {
        $app = $this->app($project);
        $r = $this->exec($project, AndroidStack::BUILD_SERVICE, ['sh', './gradlew', ":{$app['module']}:assembleDebug", '--console=plain'], (int) config('cockpit.android.build_timeout'));

        return ['ok' => $r['ok'], 'output' => GradleOutput::summarize($r['output'], $r['ok'])];
    }

    /** Instala o APK de debug mais novo do módulo (precisa de build antes). */
    public function install(Project $project): array
    {
        $app = $this->app($project);
        $apk = '$(ls -t /app/'.$app['module'].'/build/outputs/apk/debug/*.apk 2>/dev/null | head -1)';

        return $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['sh', '-c', 'apk='.$apk.'; [ -n "$apk" ] || { echo "Nenhum APK de debug — rode o build antes."; exit 1; }; adb install -r -t "$apk"'], 300);
    }

    public function launch(Project $project): array
    {
        return $this->adb($project, ['shell', 'monkey', '-p', $this->appId($project), '-c', 'android.intent.category.LAUNCHER', '1']);
    }

    public function forceStop(Project $project): array
    {
        return $this->adb($project, ['shell', 'am', 'force-stop', $this->appId($project)]);
    }

    /** Build + instalar + abrir: o "salvei, quero ver" do Android. */
    public function run(Project $project): array
    {
        $build = $this->build($project);
        if (! $build['ok']) {
            return ['ok' => false, 'output' => "Build falhou:\n".$build['output']];
        }

        if (AndroidDeviceProfile::for($project) === null) {
            return ['ok' => false, 'output' => "Build ok, mas o emulador ainda não foi criado — defina a tela no preview.\n".$build['output']];
        }

        if (! $this->booted($project) && ! $this->waitBoot($project)) {
            return ['ok' => false, 'output' => 'Build ok, mas o emulador não terminou de iniciar. Veja os logs do serviço emulator.'];
        }

        $install = $this->install($project);
        if (! $install['ok']) {
            return ['ok' => false, 'output' => "Build ok, instalação falhou:\n".$install['output']];
        }

        $this->forceStop($project);
        $this->launch($project);

        return ['ok' => true, 'output' => "Build, instalação e app aberto.\n".$build['output']];
    }

    /**
     * Tela como texto com [ref=N]; guarda o centro de cada ref pra tap().
     */
    public function snapshot(Project $project, ?string $filter = null): string
    {
        // O uiautomator espera a tela ficar parada: a 1ª chamada depois do
        // boot e telas animando (loading infinito) demoram.
        $r = $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['sh', '-c', 'adb shell uiautomator dump /sdcard/cockpit-ui.xml >/dev/null && adb shell cat /sdcard/cockpit-ui.xml'], 60);
        if (! $r['ok']) {
            throw new RuntimeException('uiautomator falhou: '.trim($r['output']).' — se a tela tem animação contínua, use android_print.');
        }

        $ui = UiHierarchy::parse(substr($r['output'], (int) strpos($r['output'], '<')), $filter);
        Cache::put($this->refsKey($project), $ui->refs, self::REFS_TTL);

        return $ui->text;
    }

    public function tap(Project $project, ?int $ref = null, ?int $x = null, ?int $y = null): array
    {
        if ($ref !== null) {
            $point = Cache::get($this->refsKey($project))[$ref] ?? throw new RuntimeException("ref={$ref} não existe (a tela mudou?) — tire um snapshot de novo.");
            [$x, $y] = [$point['x'], $point['y']];
        }

        if ($x === null || $y === null) {
            throw new RuntimeException('Diga ref, ou x e y.');
        }

        return $this->adb($project, ['shell', 'input', 'tap', (string) $x, (string) $y]);
    }

    /** Digita no campo focado (toque nele antes). */
    public function type(Project $project, string $text): array
    {
        return $this->adb($project, ['shell', 'input', 'text', self::inputText($text)]);
    }

    public function key(Project $project, string $key): array
    {
        $code = self::KEYS[$key] ?? throw new RuntimeException("Tecla desconhecida: {$key}. Use: ".implode(', ', array_keys(self::KEYS)).'.');

        return $this->adb($project, ['shell', 'input', 'keyevent', $code]);
    }

    public function swipe(Project $project, int $x1, int $y1, int $x2, int $y2, int $ms = 300): array
    {
        return $this->adb($project, ['shell', 'input', 'swipe', ...array_map('strval', [$x1, $y1, $x2, $y2, $ms])]);
    }

    public function rotate(Project $project): array
    {
        $current = trim($this->adb($project, ['shell', 'settings', 'get', 'system', 'user_rotation'])['output']);

        $this->adb($project, ['shell', 'settings', 'put', 'system', 'accelerometer_rotation', '0']);

        return $this->adb($project, ['shell', 'settings', 'put', 'system', 'user_rotation', $current === '0' ? '1' : '0']);
    }

    /** PNG da tela, em base64. */
    public function screenshot(Project $project): string
    {
        $r = $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['adb', 'exec-out', 'screencap', '-p'], 30, raw: true);
        if (! $r['ok'] || ! str_starts_with($r['output'], "\x89PNG")) {
            throw new RuntimeException('screencap falhou.');
        }

        return base64_encode($r['output']);
    }

    /** Logcat do app (pid dele), senão só erros do sistema. */
    public function logcat(Project $project, int $lines = 200): string
    {
        $id = $this->appId($project);
        $script = 'pid=$(adb shell pidof '.escapeshellarg($id).' | tr -d \'\r\'); '
            .'if [ -n "$pid" ]; then adb logcat -d -t '.$lines.' --pid="$pid"; '
            .'else echo "(app não está rodando — erros recentes do sistema)"; adb logcat -d -t '.$lines.' "*:E"; fi';

        return $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['sh', '-c', $script], 30)['output'];
    }

    /** `input text` roda no shell do Android: espaço vira %s e aspas simples protegem o resto. */
    public static function inputText(string $text): string
    {
        return "'".str_replace("'", "'\\''", str_replace(' ', '%s', $text))."'";
    }

    private function appId(Project $project): string
    {
        return $this->app($project)['application_id'] ?? throw new RuntimeException('Não achei o applicationId no build.gradle do módulo.');
    }

    /** @param array<int, string> $args */
    private function adb(Project $project, array $args, int $timeout = 30): array
    {
        return $this->exec($project, AndroidStack::EMULATOR_SERVICE, ['adb', ...$args], $timeout);
    }

    /**
     * @param  array<int, string>  $command
     * @return array{ok: bool, output: string}
     */
    private function exec(Project $project, string $service, array $command, int $timeout, bool $raw = false): array
    {
        if ($service === AndroidStack::EMULATOR_SERVICE && AndroidDeviceProfile::for($project) === null) {
            throw new RuntimeException('Emulador ainda não criado — defina a tela no preview (ou configurar_android com largura/altura/dpi).');
        }

        try {
            // stdin fechado: `adb exec-out` espera nele e trava sem isso.
            $result = Process::path($project->path)
                ->timeout($timeout)
                ->input('')
                ->run(SafeSubprocessEnv::wrap(['docker', 'compose', 'exec', '-T', $service, ...$command]));
        } catch (ProcessTimedOutException) {
            return ['ok' => false, 'output' => "Passou de {$timeout}s sem terminar ({$service})."];
        }

        $output = $raw ? $result->output() : $result->output().$result->errorOutput();

        if (! $result->successful() && str_contains($result->errorOutput(), 'is not running')) {
            $output = "Serviço {$service} parado — suba o projeto (subir) primeiro.\n".$output;
        }

        return ['ok' => $result->successful(), 'output' => $output];
    }

    private function refsKey(Project $project): string
    {
        return "android.refs.{$project->id}";
    }
}
