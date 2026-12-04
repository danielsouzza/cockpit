<?php

namespace App\Domain\Projects\Android;

use App\Models\Project;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Emulador de um projeto Android: API (versão do Android) + tela em px e
 * dpi, definidos pela pessoa no preview (ou pelo Claude, configurar_android).
 * Sem modelos prontos de propósito — cada app tem o seu aparelho (totem,
 * celular…). Guardada em projects.android_device; null = emulador ainda
 * não criado (o override só tem o build). Vira EMULATOR_WIDTH/HEIGHT/
 * DENSITY no override (AndroidStack).
 */
final class AndroidDeviceProfile
{
    /** @return array{api: int, width: int, height: int, density: int}|null */
    public static function for(Project $project): ?array
    {
        $d = $project->android_device;

        return is_array($d) && isset($d['width'], $d['height'], $d['density'])
            ? self::make((int) ($d['api'] ?? config('cockpit.android.api_level')), (int) $d['width'], (int) $d['height'], (int) $d['density'])
            : null;
    }

    /** @return array{api: int, width: int, height: int, density: int} */
    public static function make(int $api, int $width, int $height, int $density): array
    {
        return ['api' => $api, 'width' => $width, 'height' => $height, 'density' => $density];
    }

    /** @return array<int, string> API => nome do Android */
    public static function apiLevels(): array
    {
        return config('cockpit.android.api_levels');
    }

    /** API sugerida: a compileSdk do app, se o emulador tiver; senão a padrão. */
    public static function suggestedApi(?array $app): int
    {
        $levels = self::apiLevels();
        $compile = $app['compile_sdk'] ?? null;

        return isset($levels[$compile]) ? (int) $compile : (int) config('cockpit.android.api_level');
    }

    public static function rules(bool $required = true): array
    {
        // Opcional (configurar_android): ou vêm os três, ou nenhum. API
        // sem valor = sugerida (compileSdk do app).
        $presence = $required ? 'required' : 'required_with:width,height,density';

        return [
            'api' => ['nullable', 'integer', Rule::in(array_keys(self::apiLevels()))],
            'width' => ['nullable', $presence, 'integer', 'between:240,4096'],
            'height' => ['nullable', $presence, 'integer', 'between:240,4096'],
            'density' => ['nullable', $presence, 'integer', 'between:80,800'],
        ];
    }

    /**
     * null = nada pedido (mantém o atual). minSdk do app acima da API =
     * o APK não instala: recusa já.
     */
    public static function fromInput(array $data, ?array $app = null): ?array
    {
        if (! isset($data['width'], $data['height'], $data['density'])) {
            return null;
        }

        $api = (int) ($data['api'] ?? self::suggestedApi($app));
        $min = $app['min_sdk'] ?? null;
        if ($min !== null && $api < $min) {
            throw new RuntimeException("API {$api} é menor que o minSdk {$min} do app — o APK não instala.");
        }

        return self::make($api, (int) $data['width'], (int) $data['height'], (int) $data['density']);
    }

    /** @return array<string, string> */
    public static function env(array $device): array
    {
        return ['EMULATOR_API' => (string) $device['api'], 'EMULATOR_SYSTEM_IMAGE' => (string) config('cockpit.android.system_image'), 'EMULATOR_WIDTH' => (string) $device['width'], 'EMULATOR_HEIGHT' => (string) $device['height'], 'EMULATOR_DENSITY' => (string) $device['density']];
    }
}
