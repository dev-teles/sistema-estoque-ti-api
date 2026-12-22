<?php

namespace App\Http\Controllers;

use App\Exceptions\RegraNegocioException;
use App\Models\Clinica;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Clínicas atendidas e a Sede. Sem exclusão: o histórico de baixas aponta para elas. */
class ClinicaController extends Controller
{
    /** Por padrão só as ativas; ?todas=1 inclui as desativadas (tela de gestão). */
    public function index(Request $request): JsonResponse
    {
        $query = Clinica::ordenadas();

        if (! $request->boolean('todas')) {
            $query->ativas();
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:150', 'unique:clinicas,nome'],
            'endereco' => ['nullable', 'string', 'max:255'],
            'ativa' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => Clinica::create($dados)->refresh()], 201);
    }

    public function update(Request $request, Clinica $clinica): JsonResponse
    {
        $dados = $request->validate([
            'nome' => ['sometimes', 'string', 'min:2', 'max:150', Rule::unique('clinicas', 'nome')->ignore($clinica->id)],
            'endereco' => ['nullable', 'string', 'max:255'],
            'ativa' => ['sometimes', 'boolean'],
        ]);

        if ($clinica->sede && array_key_exists('ativa', $dados) && ! $dados['ativa']) {
            throw new RegraNegocioException('A Sede não pode ser desativada.');
        }

        $clinica->update($dados);

        return response()->json(['data' => $clinica]);
    }
}
