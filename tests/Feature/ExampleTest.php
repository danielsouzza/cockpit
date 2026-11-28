<?php

it('abre o dashboard sem login', function () {
    $this->get('/')->assertOk();
});

it('não tem mais rotas de conta', function () {
    $this->get('/login')->assertNotFound();
    $this->get('/register')->assertNotFound();
});
