<?php

use App\Domain\Projects\Android\AndroidDevice;
use App\Domain\Projects\Android\GradleOutput;
use App\Domain\Projects\Android\UiHierarchy;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Provisioning\StackDetector;
use Illuminate\Support\Facades\File;

function androidProject(array $files): string
{
    $dir = sys_get_temp_dir().'/android-stack-'.uniqid();
    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$dir}/{$name}"));
        file_put_contents("{$dir}/{$name}", is_array($content) ? json_encode($content) : $content);
    }

    return $dir;
}

const KOTLIN_APP = <<<'KTS'
plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.android)
}
android {
    namespace = "com.example.demo"
    compileSdk = 34
    defaultConfig {
        applicationId = "com.example.demo.app"
        minSdk = 24
    }
    buildFeatures { compose = true }
}
KTS;

describe('detecção', function () {
    it('detecta app Kotlin com catálogo de versões (AGP 8 → JDK 17)', function () {
        $dir = androidProject([
            'settings.gradle.kts' => 'include(":app")',
            'app/build.gradle.kts' => KOTLIN_APP,
            'core/build.gradle.kts' => 'plugins { alias(libs.plugins.android.library) }',
            'gradle/libs.versions.toml' => "[versions]\nagp = \"8.5.2\"\nkotlin = \"2.0.0\"\n",
        ]);

        expect(AndroidStack::detect($dir))->toBe([
            'kind' => 'android',
            'label' => 'Android nativo (Kotlin, Jetpack Compose)',
            'module' => 'app',
            'application_id' => 'com.example.demo.app',
            'compile_sdk' => 34,
            'min_sdk' => 24,
            'agp' => '8.5.2',
            'jdk' => 17,
        ]);
    });

    it('detecta Java com Groovy e AGP antigo no buildscript (AGP 7 → JDK 11)', function () {
        $dir = androidProject([
            'settings.gradle' => "include ':mobile'",
            'build.gradle' => "buildscript { dependencies { classpath 'com.android.tools.build:gradle:7.4.2' } }",
            'mobile/build.gradle' => "apply plugin: 'com.android.application'\nandroid { compileSdkVersion 33\n defaultConfig { applicationId 'br.com.loja'\n minSdkVersion 21 } }",
        ]);

        expect(AndroidStack::detect($dir))->toMatchArray([
            'label' => 'Android nativo (Java)',
            'module' => 'mobile',
            'application_id' => 'br.com.loja',
            'compile_sdk' => 33,
            'min_sdk' => 21,
            'jdk' => 11,
        ]);
    });

    it('não confunde app React Native/Capacitor com nativo', function () {
        $dir = androidProject([
            'package.json' => ['dependencies' => ['react-native' => '0.74.0']],
            'settings.gradle' => '',
            'app/build.gradle' => "apply plugin: 'com.android.application'",
        ]);

        expect(AndroidStack::detect($dir))->toBeNull()
            ->and(StackDetector::detect($dir)['android'])->toBeNull();
    });

    it('sem settings.gradle ou sem módulo de app não é Android', function () {
        expect(AndroidStack::detect(androidProject(['app/build.gradle' => "apply plugin: 'com.android.application'"])))->toBeNull()
            ->and(AndroidStack::detect(androidProject(['settings.gradle' => '', 'lib/build.gradle' => "apply plugin: 'com.android.library'"])))->toBeNull();
    });

    it('Android vem antes do Node: package.json de ferramenta não vira projeto Node', function () {
        $dir = androidProject([
            'package.json' => ['scripts' => ['start' => 'node x.js'], 'devDependencies' => ['husky' => '9']],
            'settings.gradle.kts' => '',
            'app/build.gradle.kts' => KOTLIN_APP,
        ]);

        expect(StackDetector::detect($dir))->toMatchArray(['laravel' => false, 'node' => null])
            ->and(StackDetector::detect($dir)['android']['module'])->toBe('app');
    });
});

it('gera o override: build com volumes compartilhados, emulador com KVM e só ele no Traefik', function () {
    config(['cockpit.android.emulator' => ['cpus' => 4, 'ram_mb' => 3072, 'mem_limit' => '5g']]);

    $yaml = AndroidStack::compose(['module' => 'app', 'jdk' => 17], 'demo', '1000:1000', 'proxy', ['api' => 34, 'width' => 1080, 'height' => 1920, 'density' => 240]);

    expect($yaml)
        ->toContain("  build:\n    image: cockpit/android-build:17\n    user: \"1000:1000\"")
        ->toContain('- cockpit-android-sdk:/opt/android-sdk')
        ->toContain('- cockpit-gradle:/cache/gradle')
        ->toContain("  emulator:\n    image: cockpit/android-emulator:r3")
        ->toContain('EMULATOR_API: "34"')
        ->toContain('- /dev/kvm:/dev/kvm')
        ->toContain('- .:/app:ro')
        ->toContain('traefik.http.routers.demo.rule=Host(`demo.localhost`)')
        ->toContain('loadbalancer.server.port=8000')
        ->toContain("  cockpit-gradle:\n    external: true")
        ->toContain('EMULATOR_HEIGHT: "1920"')
        ->and(substr_count($yaml, 'traefik.enable=true'))->toBe(1);
});

it('sem tela definida o override só tem o build (emulador nasce no preview)', function () {
    $yaml = AndroidStack::compose(['module' => 'app', 'jdk' => 17], 'demo', '1000:1000', 'proxy');

    expect($yaml)->toContain('  build:')
        ->not->toContain('  emulator:')
        ->not->toContain('traefik')
        ->not->toContain('avd:');
});

it('lê a árvore da tela com refs e o centro de cada uma', function () {
    $ui = UiHierarchy::parse(file_get_contents(base_path('tests/Fixtures/android/ui-login.xml')));

    expect($ui->text)->toBe(implode("\n", [
        '[ref=1] TextView "Bem-vindo" #title',
        '[ref=2] EditText (E-mail) #email [clicável, editável, focado]',
        '[ref=3] Button "Entrar" #login [clicável, desativado]',
    ]))->and($ui->refs)->toBe([1 => ['x' => 540, 'y' => 245], 2 => ['x' => 540, 'y' => 383], 3 => ['x' => 540, 'y' => 543]]);

    expect(UiHierarchy::parse(file_get_contents(base_path('tests/Fixtures/android/ui-login.xml')), 'entrar')->text)
        ->toBe('[ref=1] Button "Entrar" #login [clicável, desativado]');
});

it('escapa texto pro input text do shell do Android', function () {
    expect(AndroidDevice::inputText("it's a test"))->toBe("'it'\\''s%sa%stest'");
});

it('resume erro do Gradle pela causa, não pelo começo', function () {
    $out = implode("\n", [
        '> Task :app:preBuild UP-TO-DATE',
        ...array_fill(0, 300, '> Task :app:something'),
        'e: file:///app/app/src/main/java/com/example/MainActivity.kt:12:5 Unresolved reference: Foo',
        'FAILURE: Build failed with an exception.',
        '* What went wrong:',
        "Execution failed for task ':app:compileDebugKotlin'.",
    ]);

    $summary = GradleOutput::summarize($out, false);

    expect($summary)->toContain('Unresolved reference: Foo')
        ->toContain("Execution failed for task ':app:compileDebugKotlin'.")
        ->not->toContain('> Task :app:something');
});
