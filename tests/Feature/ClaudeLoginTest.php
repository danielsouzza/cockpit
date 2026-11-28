<?php

use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']));

it('mostra o terminal de login quando o claude não está logado', function () {
    Http::fake(['runner/claude/status' => Http::response(['logged_in' => false])]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('claudeLogin.wsUrl', fn ($url) => str_ends_with($url, '/ws/sessions/login?token=secret')));
});

it('esconde quando já está logado ou o runner não responde', function (array|int $response) {
    Http::fake(['runner/claude/status' => is_int($response) ? Http::response('', $response) : Http::response($response)]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('claudeLogin', null));
})->with([[['logged_in' => true]], [500]]);

it('abre o terminal de login no agent-runner', function () {
    Http::fake(['runner/claude/login' => Http::response(['ok' => true])]);

    $this->postJson(route('claude.login'))->assertOk();

    Http::assertSent(fn ($request) => $request->url() === 'http://runner/claude/login' && $request->hasHeader('Authorization', 'Bearer secret'));
});
