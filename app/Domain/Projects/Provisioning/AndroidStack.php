<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Android\AndroidDeviceProfile;
use RuntimeException;

/**
 * Projeto Android nativo (Gradle, Kotlin/Java). Igual ao NodeStack, o
 * stack inteiro vai no docker-compose.override.yml local — nada
 * versionado muda (nem local.properties: o SDK chega por ANDROID_HOME).
 *
 * - `build`: JDK + SDK + Gradle (imagem cockpit/android-build:<jdk>),
 *   parado; `./gradlew` roda por `docker compose exec build`. SDK e cache
 *   do Gradle em volumes externos compartilhados entre projetos.
 * - `emulator`: emulador headless + ws-scrcpy (cockpit/android-emulator),
 *   único serviço no Traefik → o preview mostra a tela. Monta o projeto
 *   só leitura pra instalar o APK com o adb dele: o adb nunca sai do
 *   container.
 *
 * As imagens vêm de docker/android/ (AndroidImages). Operações no
 * aparelho (build, instalar, tocar…): App\Domain\Projects\Android.
 */
class AndroidStack
{
    public const KEY = 'android';

    public const BUILD_SERVICE = 'build';

    public const EMULATOR_SERVICE = 'emulator';

    /** Porta do ws-scrcpy dentro do container do emulador. */
    public const SCREEN_PORT = 8000;

    private const OVERRIDE = 'docker-compose.override.yml';

    /** package.json com isto = app híbrido (pasta android/ gerada), não nativo. */
    private const HYBRID_DEPS = ['react-native', 'expo', '@capacitor/core', 'cordova-android', '@nativescript/core'];

    private const APP_PLUGIN = '/com\.android\.application|plugins\.android\.application/';

    /**
     * O que construir, ou null se não for Android nativo.
     *
     * @return array{kind: string, label: string, module: string, application_id: ?string, compile_sdk: ?int, min_sdk: ?int, agp: ?string, jdk: int}|null
     */
    public static function detect(string $dir): ?array
    {
        if (self::isHybrid($dir) || (! is_file("{$dir}/settings.gradle") && ! is_file("{$dir}/settings.gradle.kts"))) {
            return null;
        }

        $module = self::appModule($dir);
        if ($module === null) {
            return null;
        }

        $build = self::read("{$dir}/{$module}/build.gradle.kts") ?? self::read("{$dir}/{$module}/build.gradle") ?? '';
        $agp = self::agpVersion($dir);
        $kotlin = is_dir("{$dir}/{$module}/src/main/kotlin") || preg_match('/kotlin|org\.jetbrains\.kotlin/', $build) === 1;
        $compose = preg_match('/compose\s*(=|\()\s*true|compose\s+true/', $build) === 1;

        return [
            'kind' => self::KEY,
            'label' => 'Android nativo ('.($kotlin ? 'Kotlin' : 'Java').($compose ? ', Jetpack Compose' : '').')',
            'module' => $module,
            'application_id' => self::match('/applicationId\s*=?\s*["\']([\w.]+)["\']/', $build)
                ?? self::match('/namespace\s*=?\s*["\']([\w.]+)["\']/', $build),
            'compile_sdk' => self::intOrNull(self::match('/compileSdk(?:Version)?\s*=?\s*\(?\s*(\d+)/', $build)),
            'min_sdk' => self::intOrNull(self::match('/minSdk(?:Version)?\s*=?\s*\(?\s*(\d+)/', $build)),
            'agp' => $agp,
            'jdk' => self::jdkFor($agp),
        ];
    }

    /**
     * Compose do projeto (vai inteiro pro override local).
     *
     * @param  array{module?: string, jdk?: int}  $preset
     * @param  array{api: int, width: int, height: int, density: int}|null  $device  tela; null = emulador
     *                                                                               ainda não criado (só o build)
     */
    public static function compose(array $preset, string $slug, string $user, string $network, ?array $device = null): string
    {
        $config = config('cockpit.android');
        $jdk = (int) ($preset['jdk'] ?? $config['default_jdk']);
        ['sdk' => $sdkVolume, 'gradle' => $gradleVolume] = $config['volumes'];

        $y = "# Gerado pelo Cockpit — local (.git/info/exclude), nunca commitado.\n"
            ."# Android nativo: build (Gradle) + emulator (tela no preview). Ver AndroidStack.\n"
            ."services:\n"
            .'  '.self::BUILD_SERVICE.":\n"
            .'    image: '.AndroidImages::buildTag($jdk)."\n"
            ."    user: \"{$user}\"\n"
            ."    init: true\n"
            ."    working_dir: /app\n"
            ."    volumes:\n"
            ."      - .:/app\n"
            ."      - {$sdkVolume}:/opt/android-sdk\n"
            ."      - {$gradleVolume}:/cache/gradle\n"
            ."    environment:\n"
            ."      GRADLE_USER_HOME: /cache/gradle\n"
            ."      ANDROID_HOME: /opt/android-sdk\n"
            ."      HOME: /tmp\n"
            .($device === null ? '' : self::emulatorYaml($slug, $network, $device))
            ."\nvolumes:\n"
            .($device === null ? '' : "  avd: {}\n")
            ."  {$sdkVolume}:\n    external: true\n"
            ."  {$gradleVolume}:\n    external: true\n";

        return $device === null ? $y : $y.ComposeStack::networksFooter($network);
    }

    /** Emulador com a tela escolhida pro projeto — o único serviço no Traefik. */
    private static function emulatorYaml(string $slug, string $network, array $device): string
    {
        $emulator = config('cockpit.android.emulator');
        $sdkVolume = config('cockpit.android.volumes.sdk');
        $env = ['EMULATOR_CPUS' => $emulator['cpus'], 'EMULATOR_RAM_MB' => $emulator['ram_mb'], ...AndroidDeviceProfile::env($device)];

        return '  '.self::EMULATOR_SERVICE.":\n"
            .'    image: '.AndroidImages::emulatorTag()."\n"
            ."    devices:\n"
            ."      - /dev/kvm:/dev/kvm\n"
            ."    mem_limit: {$emulator['mem_limit']}\n"
            // Dá tempo de salvar o snapshot (boot rápido no próximo start).
            ."    stop_grace_period: 60s\n"
            ."    volumes:\n"
            ."      - .:/app:ro\n"
            ."      - avd:/data\n"
            // System image da API escolhida (AndroidImages::ensureSystemImage).
            ."      - {$sdkVolume}:/opt/shared-sdk:ro\n"
            ."    environment:\n"
            .collect($env)->map(fn ($v, $k) => "      {$k}: \"{$v}\"\n")->implode('')
            .ComposeStack::traefikYaml(['networks' => ['default' => null]], $slug, self::SCREEN_PORT, $network);
    }

    public function __construct(private AndroidImages $images) {}

    /**
     * Imagens + volumes compartilhados, override e .env da raiz. Não sobe
     * nada (quem chama faz `compose->up`).
     *
     * @param  array{module?: string, jdk?: int}  $preset
     * @param  array{api: int, width: int, height: int, density: int}|null  $device
     */
    public function setup(ProvisionRun $run, ComposeStack $compose, string $path, string $slug, array $preset, bool $replace = false, ?array $device = null): void
    {
        if (is_file("{$path}/".self::OVERRIDE) && (! $replace || LocalFiles::tracked($path, self::OVERRIDE))) {
            throw new RuntimeException(self::OVERRIDE.' já vem no repositório — o Cockpit precisa desse nome pro override local.');
        }

        $jdk = (int) ($preset['jdk'] ?? config('cockpit.android.default_jdk'));
        $this->images->ensure($run, $jdk);
        $this->images->preflight($jdk);
        if ($device !== null) {
            $this->images->ensureSystemImage($run, $jdk, $device['api']);
        }

        $root = dirname($path);
        $user = (fileowner($root) ?: 1000).':'.(filegroup($root) ?: 1000);

        file_put_contents("{$path}/".self::OVERRIDE, self::compose($preset, $slug, $user, config('cockpit.infra.network'), $device));

        $compose->writeRootEnv($run, $path, ['COMPOSE_FILE' => self::OVERRIDE]);
        LocalFiles::exclude($path, LocalFiles::IGNORES);

        $run->info(sprintf('Android · módulo %s · JDK %d · %s', $preset['module'] ?? 'app', $preset['jdk'] ?? config('cockpit.android.default_jdk'), $device === null
            ? 'emulador: defina o tamanho da tela no preview'
            : "emulador API {$device['api']} · {$device['width']}×{$device['height']} → http://{$slug}.localhost"));
    }

    /** Pasta `android/` de app React Native/Expo/Capacitor não é projeto nativo. */
    private static function isHybrid(string $dir): bool
    {
        $package = json_decode((string) self::read("{$dir}/package.json"), true);
        if (! is_array($package)) {
            return false;
        }

        $deps = [...(array) ($package['dependencies'] ?? []), ...(array) ($package['devDependencies'] ?? [])];

        return array_intersect_key($deps, array_flip(self::HYBRID_DEPS)) !== [];
    }

    /** Módulo com o plugin de aplicativo: `app` se for um deles, senão o primeiro. */
    private static function appModule(string $dir): ?string
    {
        $modules = [];
        foreach (glob("{$dir}/*/build.gradle{,.kts}", GLOB_BRACE) ?: [] as $file) {
            if (preg_match(self::APP_PLUGIN, (string) file_get_contents($file))) {
                $modules[] = basename(dirname($file));
            }
        }
        sort($modules);

        return in_array('app', $modules, true) ? 'app' : ($modules[0] ?? null);
    }

    /** Versão do Android Gradle Plugin: catálogo de versões ou build da raiz. */
    private static function agpVersion(string $dir): ?string
    {
        $catalog = self::read("{$dir}/gradle/libs.versions.toml") ?? '';
        $root = (self::read("{$dir}/build.gradle.kts") ?? '').(self::read("{$dir}/build.gradle") ?? '');

        return self::match('/^\s*(?:agp|androidGradlePlugin|android-gradle-plugin|androidGradle)\s*=\s*"([\d.]+)/m', $catalog)
            ?? self::match('/com\.android\.tools\.build:gradle:([\d.]+)/', $root)
            ?? self::match('/com\.android\.application["\']\)?\s+version\s+["\']([\d.]+)/', $root);
    }

    /** JDK que o AGP exige (config cockpit.android.jdk: 1ª versão maior <= AGP). */
    public static function jdkFor(?string $agp): int
    {
        if ($agp === null) {
            return (int) config('cockpit.android.default_jdk');
        }

        $major = (int) $agp;
        $map = config('cockpit.android.jdk');
        krsort($map);

        foreach ($map as $minimum => $jdk) {
            if ($major >= $minimum) {
                return (int) $jdk;
            }
        }

        return (int) config('cockpit.android.default_jdk');
    }

    private static function read(string $file): ?string
    {
        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    private static function match(string $pattern, string $subject): ?string
    {
        return preg_match($pattern, $subject, $m) ? $m[1] : null;
    }

    private static function intOrNull(?string $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
