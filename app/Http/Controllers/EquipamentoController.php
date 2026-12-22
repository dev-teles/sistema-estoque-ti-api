<?php

namespace App\Http\Controllers;

use App\Models\Equipamento;
use App\Services\ImportacaoEquipamentos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EquipamentoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'tipo' => ['nullable', Rule::in(Equipamento::TIPOS)],
            'status' => ['nullable', Rule::in(Equipamento::STATUSES)],
            'setor' => ['nullable', 'string'],
            'search' => ['nullable', 'string'],
            'sem_responsavel' => ['nullable', 'boolean'],
        ]);

        $query = Equipamento::with(['item:id,nome', 'user:id,name'])
            ->orderBy('setor')
            ->orderBy('tipo')
            ->orderBy('modelo')
            ->orderBy('id'); // desempate: sem ele, a paginação pode repetir ou pular registros

        if ($tipo = $request->query('tipo')) {
            $query->where('tipo', $tipo);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($setor = $request->query('setor')) {
            $query->where('setor', $setor);
        }
        // Impressora sem pessoa é de uso do setor; notebook em uso, ou algo sem setor, precisa de um responsável.
        if ($request->boolean('sem_responsavel')) {
            $query->whereNull('pessoa')->where('status', 'em_uso')
                ->where(fn ($q) => $q->where('tipo', 'notebook')->orWhere('setor', Equipamento::SEM_SETOR));
        }
        if ($busca = $request->query('search')) {
            $like = $this->termoLike((string) $busca);
            $query->where(function ($q) use ($like) {
                $q->where('numero_serie', 'like', $like)
                    ->orWhere('modelo', 'like', $like)
                    ->orWhere('setor', 'like', $like)
                    ->orWhere('pessoa', 'like', $like)
                    ->orWhere('patrimonio', 'like', $like);
            });
        }

        $paginated = $query->paginate($this->perPage($request, 50));

        $setores = Equipamento::query()
            ->select('setor')
            ->distinct()
            ->orderBy('setor')
            ->pluck('setor');

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'setores' => $setores,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $dados = $this->validar($request);
        $dados['user_id'] = $request->user()?->id;

        $equipamento = Equipamento::create($dados)->load(['item:id,nome', 'user:id,name']);

        return response()->json(['data' => $equipamento], 201);
    }

    public function update(Request $request, Equipamento $equipamento): JsonResponse
    {
        $dados = $this->validar($request, $equipamento->id);
        $dados['user_id'] = $request->user()?->id;

        $equipamento->update($dados);

        return response()->json(['data' => $equipamento->fresh(['item:id,nome', 'user:id,name'])]);
    }

    public function destroy(Equipamento $equipamento): JsonResponse
    {
        $equipamento->delete();

        return response()->json(['message' => 'Equipamento removido.']);
    }

    /** Lê a planilha e mostra o que seria importado, sem gravar. */
    public function previa(Request $request, ImportacaoEquipamentos $importacao): JsonResponse
    {
        return response()->json(['data' => $importacao->analisar($this->planilha($request))]);
    }

    public function importar(Request $request, ImportacaoEquipamentos $importacao): JsonResponse
    {
        return response()->json(['data' => $importacao->importar($this->planilha($request), $request->user()?->id)]);
    }

    private function planilha(Request $request): string
    {
        $request->validate(['arquivo' => ['required', 'file', 'max:2048']], [
            'arquivo.required' => 'Escolha uma planilha .xlsx.',
            'arquivo.file' => 'Escolha uma planilha .xlsx.',
            'arquivo.max' => 'A planilha excede o tamanho máximo permitido (2 MB).',
        ]);

        return $request->file('arquivo')->getRealPath();
    }

    private function validar(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'tipo' => ['required', Rule::in(Equipamento::TIPOS)],
            'item_id' => ['nullable', $this->existe('itens')],
            'modelo' => ['required', 'string', 'max:150'],
            'patrimonio' => [
                'required',
                'string',
                'regex:/^\d{4}$/',
                Rule::unique('equipamentos', 'patrimonio')->ignore($ignoreId),
            ],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'setor' => ['required', 'string', 'max:100'],
            'pessoa' => ['nullable', 'string', 'max:150'],
            'status' => ['required', Rule::in(Equipamento::STATUSES)],
            'observacao' => ['nullable', 'string', 'max:500'],
        ], [
            'patrimonio.required' => 'O número de patrimônio é obrigatório.',
            'patrimonio.regex' => 'O número de patrimônio deve ter exatamente 4 dígitos (ex: 2136).',
            'patrimonio.unique' => 'Já existe um equipamento cadastrado com este número de patrimônio.',
        ]);
    }
}
