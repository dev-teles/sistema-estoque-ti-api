<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Recurso obsoleto do PHP vira erro: o aviso aparece aqui, antes de virar falha numa versão nova.
        $this->withoutDeprecationHandling();
    }
}
