<?php

namespace App\Http\Requests;

use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Provisioning\ComposeStack;
use App\Domain\Projects\Provisioning\NodeStack;
use App\Domain\Projects\Provisioning\TemplateCatalog;
use App\Domain\Services\ServiceCatalog;
use App\Models\Project;
use App\Models\ProjectProvision;
use App\Models\Service;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProvisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // A configuração automática é opcional quando o Claude assume
        // depois do clone. Um Compose sem entrada detectada fica pra ele.
        if ($this->input('source') === 'github' && $this->boolean('claude')
            && $this->filled('compose_file') && ! $this->filled(['web_service', 'web_port'])) {
            $this->merge([
                'runtime' => null,
                'compose_file' => null,
                'web_service' => null,
                'web_port' => null,
                'env' => [],
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'source' => ['required', Rule::in(['template', 'github', 'ai'])],
            // "Com IA": o que criar + serviços do Cockpit escolhidos (vazio = Claude decide).
            'prompt' => ['required_if:source,ai', 'nullable', 'string', 'max:4000'],
            'ai_services' => ['nullable', 'array'],
            'ai_services.*' => ['integer', Rule::exists('services', 'id')],
            'template' => ['required_if:source,template', 'nullable', 'string', Rule::in(array_column(app(TemplateCatalog::class)->all(), 'slug'))],
            // owner/repo ou URL — vira argumento do git: sem "-" na frente.
            'repository' => ['required_if:source,github', 'nullable', 'string', 'max:255', 'not_regex:/^-/'],
            'branch' => ['nullable', 'string', 'max:255', 'not_regex:/^-/'],
            'name' => ['required', 'string', 'max:60'],
            // Nome da pasta dentro de projects_dir (= slug/subdomínio).
            'folder' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
            // id de um serviço de banco, ou sqlite / none (mantém o .env).
            'database' => ['required_unless:source,ai', 'nullable', function ($attribute, $value, $fail) {
                if (! in_array($value, ['sqlite', 'none'], true) && ! Service::whereIn('type', ServiceCatalog::ofCategory('database'))->whereKey($value)->exists()) {
                    $fail('Banco inválido.');
                }
            }],
            'redis' => ['nullable', Rule::exists('services', 'id')->whereIn('type', ServiceCatalog::ofCategory('cache'))],
            'mail' => ['nullable', Rule::exists('services', 'id')->whereIn('type', ServiceCatalog::ofCategory('mail'))],
            'migrate' => ['boolean'],
            'claude' => ['boolean'],
            'github_create' => ['boolean'],
            'github_owner' => ['nullable', 'string', 'max:100'],
            'github_private' => ['boolean'],
            // Conta do GitHub escolhida no filtro de repos (clone).
            'github_account' => ['nullable', 'integer', Rule::exists('integrations', 'id')->where('driver', 'github')],
            // Projeto não-Laravel: compose escolhido + entrada + variáveis.
            'compose_file' => ['nullable', 'string', 'max:120', 'regex:/^[\w.-]+\.ya?ml$/'],
            'web_service' => ['required_with:compose_file', 'nullable', 'string', 'max:63', 'regex:'.ComposeStack::SERVICE_NAME],
            'web_port' => ['required_with:compose_file', 'nullable', 'integer', 'between:1,65535'],
            // Como rodar um repo não-Laravel: compose do repo, Node direto ou
            // Android nativo (o provisionador detecta módulo/JDK no clone).
            'runtime' => ['nullable', Rule::in(['compose', 'node', AndroidStack::KEY])],
            'node_kind' => ['required_if:runtime,node', 'nullable', Rule::in(['node', 'static'])],
            'node_version' => ['nullable', 'integer', 'between:14,30'],
            'node_install' => ['nullable', 'string', 'max:300'],
            'node_command' => ['required_if:node_kind,node', 'nullable', 'string', 'max:500'],
            'node_port' => ['required_if:runtime,node', 'nullable', 'integer', 'between:1,65535'],
            'env' => ['nullable', 'array'],
            'env.*' => ['array'],
            'env.*.*.key' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/'],
            'env.*.*.value' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'node_command.required_if' => 'Informe o comando que sobe o projeto.',
            'prompt.required_if' => 'Descreva o projeto que o Claude vai criar.',
            'compose_file.regex' => 'Arquivo compose precisa estar na raiz do repositório (.yml/.yaml).',
            'env.*.*.key.regex' => 'Nome de variável inválido.',
            'folder.regex' => 'Use só minúsculas, números, - e _ (vira o subdomínio .localhost).',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $folder = (string) $this->input('folder');
            $slug = $this->slug();

            if (file_exists($this->path())) {
                $validator->errors()->add('folder', "Já existe {$this->path()}.");
            }

            if (Service::where('name', $slug)->exists()) {
                $validator->errors()->add('folder', "\"{$slug}\" já é o nome de um serviço ({$slug}.localhost).");
            }

            if (Project::where('slug', $slug)->orWhere('path', $this->path())->exists()) {
                $validator->errors()->add('folder', "Já tem um projeto \"{$slug}\" no Cockpit.");
            }

            if (ProjectProvision::whereIn('status', ['pending', 'running'])->where('path', $this->path())->exists()) {
                $validator->errors()->add('folder', "{$folder} já está sendo criado.");
            }
        }];
    }

    /**
     * env[serviço] = [{key, value}, …] → serviço → KEY → valor. Serviço
     * com nome inválido é descartado (vira chave YAML no override).
     *
     * @return array<string, array<string, string>>
     */
    public function composeEnv(): array
    {
        $out = [];

        foreach ((array) $this->input('env', []) as $service => $vars) {
            if (! preg_match(ComposeStack::SERVICE_NAME, (string) $service)) {
                continue;
            }

            foreach ((array) $vars as $var) {
                if (! empty($var['key'])) {
                    $out[$service][$var['key']] = (string) ($var['value'] ?? '');
                }
            }
        }

        return $out;
    }

    /**
     * Preset do NodeStack montado do formulário (null fora do modo Node).
     *
     * @return array<string, mixed>|null
     */
    public function nodePreset(): ?array
    {
        if ($this->input('source') !== 'github' || $this->input('runtime') !== 'node') {
            return null;
        }

        $static = $this->input('node_kind') === 'static';

        return [
            'kind' => $static ? 'static' : 'node',
            'node' => $static ? null : ((int) $this->input('node_version') ?: null),
            'install' => $static ? '' : trim((string) $this->input('node_install')),
            'command' => $static ? '' : trim((string) $this->input('node_command')),
            'port' => (int) $this->input('node_port'),
            'env' => $this->composeEnv()[NodeStack::SERVICE] ?? [],
        ];
    }

    public function slug(): string
    {
        return Str::slug((string) $this->input('folder'));
    }

    public function path(): string
    {
        return config('cockpit.projects_dir').'/'.$this->input('folder');
    }
}
