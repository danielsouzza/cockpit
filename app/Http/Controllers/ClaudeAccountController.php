<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Contas do Claude (Configurações) e a conta de cada projeto. JSON: a
 * tela de Configurações abre o terminal de login inline e consulta o
 * status sem recarregar a página.
 */
class ClaudeAccountController extends Controller
{
    public function __construct(private ClaudeAccounts $accounts) {}

    public function index(): JsonResponse
    {
        return response()->json(['accounts' => $this->accounts->all(), 'auto_switch' => AccountFailover::enabled()]);
    }

    /** Troca automática de conta quando um projeto bate no limite. */
    public function auto(Request $request): JsonResponse
    {
        Setting::put(AccountFailover::SETTING, $request->validate(['enabled' => ['required', 'boolean']])['enabled']);

        return $this->index();
    }

    public function store(Request $request): JsonResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:40']])['name'];
        $account = $this->accounts->create(trim($name));

        return $this->login($account);
    }

    public function login(ClaudeAccount $account): JsonResponse
    {
        try {
            $this->accounts->startLogin($account);
        } catch (Throwable $e) {
            return response()->json(['message' => 'agent-runner não abriu o login: '.$e->getMessage()], 502);
        }

        return response()->json([
            'account_id' => $account->id,
            'ws_url' => config('cockpit.agent_runner_ws_url')."/ws/sessions/login-{$account->slug}?token=".config('cockpit.hook_token'),
        ]);
    }

    public function stopLogin(ClaudeAccount $account): JsonResponse
    {
        $this->accounts->stopLogin($account);

        return response()->json(['ok' => true]);
    }

    /** Troca a principal; quem a segue vai junto (ClaudeAccounts::makePrimary). */
    public function primary(ClaudeAccount $account, AccountFailover $failover): JsonResponse
    {
        $moved = $this->accounts->makePrimary($account);
        $failover->resumeWaiting();

        return response()->json([...$this->index()->getData(true), ...$moved]);
    }

    /**
     * O usuário liberou o limite (resetou, comprou créditos): a conta volta
     * a valer na hora, e quem estava parado esperando conta continua.
     */
    public function release(ClaudeAccount $account, AccountFailover $failover): JsonResponse
    {
        $account->update(['limited_until' => null, 'limit_message' => null]);
        $failover->resumeWaiting();

        return $this->index();
    }

    public function destroy(ClaudeAccount $account): JsonResponse
    {
        try {
            $this->accounts->remove($account);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->index();
    }

    /**
     * Conta do projeto. 409 + busy: está respondendo agora — a tela
     * confirma e manda de novo com force.
     */
    public function assign(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['nullable', 'integer', 'exists:claude_accounts,id'],
            'force' => ['boolean'],
        ]);

        $account = isset($data['account_id']) ? ClaudeAccount::find($data['account_id']) : null;
        $result = $this->accounts->assign($project, $account, (bool) ($data['force'] ?? false));

        return response()->json(['result' => $result], $result === 'busy' ? 409 : 200);
    }
}
