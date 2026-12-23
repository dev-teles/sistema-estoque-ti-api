<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Recurso obsoleto do PHP vira erro: o aviso aparece aqui, antes de virar falha numa versão nova.
        $this->withoutDeprecationHandling();
    }

    /** O login devolve o token só no cookie HttpOnly, cifrado como o navegador o recebe. */
    protected function tokenDoLogin(TestResponse $resposta): string
    {
        $cookie = collect($resposta->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'estoque_ti_jwt');

        return Crypt::decryptString((string) $cookie?->getValue());
    }
}
