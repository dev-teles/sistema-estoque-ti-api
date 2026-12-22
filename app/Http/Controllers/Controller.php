<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

abstract class Controller
{
    /** Limites das colunas unsigned int e decimal(12,2). */
    protected const MAX_QUANTIDADE = 1000000;

    protected const MAX_VALOR = 9999999999.99;

    /** Regra `exists` com opção de restringir a itens ativos (sem soft-delete). */
    protected function existe(string $tabela, bool $apenasAtivos = false): Exists
    {
        $rule = Rule::exists($tabela, 'id');

        return $apenasAtivos ? $rule->whereNull('deleted_at') : $rule;
    }

    protected function perPage(Request $request, int $padrao = 15): int
    {
        return max(1, min(100, (int) $request->query('per_page', $padrao)));
    }

    /** Texto do termo de busca; vazio quando ausente ou enviado como lista (?search[]=x). */
    protected function busca(Request $request): string
    {
        $termo = $request->query('search');

        return is_string($termo) ? $termo : '';
    }

    /** Escapa curingas SQL (% e _) para uso seguro em queries parametrizadas com LIKE. */
    protected function termoLike(string $termo): string
    {
        return '%'.addcslashes(trim($termo), '%_\\').'%';
    }
}
