<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Imagens do Cockpit pra projetos Android (docker/android/) e os volumes
 * compartilhados. Construídas uma vez na máquina, na 1ª vez que um
 * projeto precisa: o build baixa SDK + system image (alguns GB), por isso
 * é passo próprio do provisionamento, fora do `compose up`.
 */
class AndroidImages
{
    private const BUILD_TIMEOUT = 3000;

    /** Sobe quando docker/android/emulator muda de forma incompatível. */
    private const EMULATOR_REV = 3;

    /** Onde a system image fica no volume do SDK compartilhado. */
    public static function systemImagePath(int $api): string
    {
        return 'system-images/android-'.$api.'/'.config('cockpit.android.system_image').'/x86_64';
    }

    public static function buildTag(int $jdk): string
    {
        return "cockpit/android-build:{$jdk}";
    }

    /** Uma imagem pra todas as APIs: a system image vem do volume do SDK. */
    public static function emulatorTag(): string
    {
        return 'cockpit/android-emulator:r'.self::EMULATOR_REV;
    }

    /**
     * Sem /dev/kvm o emulador fica inutilizável: falha cedo, com o motivo.
     * O `app` não monta /dev/kvm, então pergunta ao daemon com um
     * container descartável (depois de ensure(): usa a imagem de build).
     */
    public function preflight(int $jdk): void
    {
        $ok = Process::timeout(60)->run(SafeSubprocessEnv::wrap([
            'docker', 'run', '--rm', '--device', '/dev/kvm', '--entrypoint', 'test', self::buildTag($jdk), '-c', '/dev/kvm',
        ]))->successful();

        if (! $ok) {
            throw new RuntimeException('/dev/kvm indisponível no host: o emulador Android precisa de virtualização. No WSL, habilite nestedVirtualization=true no .wslconfig e reinicie o WSL.');
        }
    }

    public function ensure(ProvisionRun $run, int $jdk): void
    {
        $c = config('cockpit.android');

        foreach ($c['volumes'] as $volume) {
            $run->run(['docker', 'volume', 'create', $volume], quiet: true);
        }

        $this->build($run, self::buildTag($jdk), 'build', [
            'JDK_VERSION' => (string) $jdk,
            'CMDLINE_TOOLS' => $c['cmdline_tools'],
            'API_LEVEL' => (string) $c['api_level'],
            'BUILD_TOOLS' => $c['build_tools'],
        ]);

        $this->build($run, self::emulatorTag(), 'emulator', [
            'CMDLINE_TOOLS' => $c['cmdline_tools'],
            'WS_SCRCPY_REF' => $c['ws_scrcpy_ref'],
        ]);
    }

    /**
     * System image da API no volume do SDK (uma vez por API na máquina,
     * ~1 GB). Baixa com o sdkmanager da imagem de build.
     */
    public function ensureSystemImage(ProvisionRun $run, int $jdk, int $api): void
    {
        $volume = config('cockpit.android.volumes.sdk').':/opt/android-sdk';
        $image = '/opt/android-sdk/'.self::systemImagePath($api).'/system.img';

        $present = Process::timeout(60)->run(SafeSubprocessEnv::wrap([
            'docker', 'run', '--rm', '-v', $volume, '--entrypoint', 'test', self::buildTag($jdk), '-f', $image,
        ]))->successful();
        if ($present) {
            return;
        }

        $package = 'system-images;android-'.$api.';'.config('cockpit.android.system_image').';x86_64';
        $run->step("Android API {$api} (1ª vez nesta máquina — baixa ~1 GB)");
        $run->run(['docker', 'run', '--rm', '-v', $volume, self::buildTag($jdk), 'sh', '-c',
            'yes | sdkmanager --licenses >/dev/null; sdkmanager --install '.escapeshellarg($package).' >/dev/null && chmod -R a+rX /opt/android-sdk/system-images',
        ], timeout: self::BUILD_TIMEOUT);
    }

    /** @param array<string, string> $args */
    private function build(ProvisionRun $run, string $tag, string $dir, array $args): void
    {
        if ($this->exists($tag)) {
            return;
        }

        $run->step("Imagem {$tag} (1ª vez nesta máquina — baixa SDK, demora)");
        $buildArgs = collect($args)->flatMap(fn ($v, $k) => ['--build-arg', "{$k}={$v}"])->all();

        $run->run(['docker', 'build', '-t', $tag, ...$buildArgs, base_path("docker/android/{$dir}")], timeout: self::BUILD_TIMEOUT);
    }

    private function exists(string $tag): bool
    {
        return Process::run(SafeSubprocessEnv::wrap(['docker', 'image', 'inspect', $tag]))->successful();
    }
}
