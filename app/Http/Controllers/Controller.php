<?php

namespace App\Http\Controllers;

use App\Models\Clinica;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /** Limites das colunas unsigned int e decimal(12,2). */
    protected const MAX_QUANTIDADE = 1000000;

    protected const MAX_VALOR = 9999999999.99;

    /** Mensagens dos campos `clinica_id` (saída, reserva e confirmação de entrega). */
    protected const MENSAGENS_CLINICA = [
        'clinica_id.required' => 'Escolha a clínica ou a Sede.',
        'clinica_id.required_unless' => 'Escolha a clínica ou a Sede.',
        'clinica_id.exists' => 'Clínica inexistente ou desativada.',
    ];

    /** Regra `exists` com opção de restringir a itens ativos (sem soft-delete). */
    protected function existe(string $tabela, bool $apenasAtivos = false): Exists
    {
        $rule = Rule::exists($tabela, 'id');

        return $apenasAtivos ? $rule->whereNull('deleted_at') : $rule;
    }

    /** Regra `exists` para clínicas que ainda aceitam baixas (ativas). */
    protected function clinicaAtiva(): Exists
    {
        return Rule::exists('clinicas', 'id')->where('ativa', true);
    }

    /**
     * Setor do prédio só faz sentido na Sede: numa clínica, o vínculo é só a pessoa.
     * O texto segue o formato da tela ("Setor: RH • Pessoa: Ana").
     */
    protected function recusarSetorForaDaSede(?int $clinicaId, ?string $vinculo, string $campo): void
    {
        if (! $clinicaId || ! str_starts_with(mb_strtolower(ltrim((string) $vinculo)), 'setor:')) {
            return;
        }
        if (! Clinica::whereKey($clinicaId)->value('sede')) {
            throw ValidationException::withMessages([$campo => 'Setor do prédio só vale para a Sede.']);
        }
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
