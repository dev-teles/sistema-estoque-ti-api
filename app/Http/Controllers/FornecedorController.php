<?php

namespace App\Http\Controllers;

use App\Models\Fornecedor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FornecedorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Fornecedor::orderBy('nome');

        if ($busca = $this->busca($request)) {
            $digitos = preg_replace('/\D/', '', $busca);
            $likeNome = $this->termoLike($busca);
            $query->where(function ($q) use ($likeNome, $digitos) {
                $q->where('nome', 'like', $likeNome);
                if ($digitos !== '') {
                    $q->orWhere('cnpj', 'like', $this->termoLike($digitos));
                }
            });
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizarCnpj($request);

        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:2', 'max:150'],
            'cnpj' => ['required', 'digits:14', 'not_regex:/^(\d)\1{13}$/', 'unique:fornecedores,cnpj'],
            'contato_nome' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'telefone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9()\+\-\s]+$/'],
        ]);

        return response()->json(['data' => Fornecedor::create($dados)], 201);
    }

    public function update(Request $request, Fornecedor $fornecedor): JsonResponse
    {
        $this->normalizarCnpj($request);

        $dados = $request->validate([
            'nome' => ['sometimes', 'string', 'min:2', 'max:150'],
            'cnpj' => ['sometimes', 'digits:14', 'not_regex:/^(\d)\1{13}$/', Rule::unique('fornecedores', 'cnpj')->ignore($fornecedor->id)],
            'contato_nome' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'telefone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9()\+\-\s]+$/'],
        ]);

        $fornecedor->update($dados);

        return response()->json(['data' => $fornecedor]);
    }

    /** Guarda só os dígitos; o que não for texto segue como veio e é recusado na validação. */
    private function normalizarCnpj(Request $request): void
    {
        $cnpj = $request->input('cnpj');
        if (is_string($cnpj) || is_int($cnpj)) {
            $request->merge(['cnpj' => preg_replace('/\D/', '', (string) $cnpj)]);
        }
    }
}
