<?php

namespace App\Http\Controllers;

use App\Models\Clinica;
use App\Models\Equipamento;
use App\Services\ImportacaoEquipamentos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EquipamentoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'tipo' => ['nullable', Rule::in(Equipamento::TIPOS)],
            'status' => ['nullable', Rule::in(Equipamento::STATUSES)],
            'setor' => ['nullable', 'string'],
            'clinica_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string'],
            'sem_responsavel' => ['nullable', 'boolean'],
        ]);

        $query = Equipamento::with(['item:id,nome', 'clinica:id,nome,sede', 'user:id,name'])
            ->orderBy('clinica_id')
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
        if ($clinicaId = $request->query('clinica_id')) {
            $query->where('clinica_id', $clinicaId);
        }
        // Impressora sem pessoa é de uso do setor; notebook em uso, ou algo sem setor, precisa de um responsável
        // (numa clínica, a supervisora).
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
                    ->orWhere('patrimonio', 'like', $like)
                    ->orWhereHas('clinica', fn ($c) => $c->where('nome', 'like', $like));
            });
        }

        $paginated = $query->paginate($this->perPage($request, 50));

        $setores = Equipamento::query()
            ->whereNotNull('setor')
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

        $equipamento = Equipamento::create($dados)->load(['item:id,nome', 'clinica:id,nome,sede', 'user:id,name']);

        return response()->json(['data' => $equipamento], 201);
    }

    public function update(Request $request, Equipamento $equipamento): JsonResponse
    {
        $dados = $this->validar($request, $equipamento);
        $dados['user_id'] = $request->user()?->id;

        $equipamento->update($dados);

        return response()->json(['data' => $equipamento->fresh(['item:id,nome', 'clinica:id,nome,sede', 'user:id,name'])]);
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

    private function validar(Request $request, ?Equipamento $atual = null): array
    {
        // Equipamento que já está numa clínica desativada continua editável sem mudar de local.
        $continuaNoLocal = $atual && (int) $request->input('clinica_id') === (int) $atual->clinica_id;

        $dados = $request->validate([
            'tipo' => ['required', Rule::in(Equipamento::TIPOS)],
            'item_id' => ['nullable', $this->existe('itens')],
            'modelo' => ['required', 'string', 'max:150'],
            'patrimonio' => [
                'required',
                'string',
                'regex:/^\d{4}$/',
                Rule::unique('equipamentos', 'patrimonio')->ignore($atual?->id),
            ],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'clinica_id' => ['required', 'integer', $continuaNoLocal ? $this->existe('clinicas') : $this->clinicaAtiva()],
            'setor' => ['nullable', 'string', 'max:100'],
            'pessoa' => ['nullable', 'string', 'max:150'],
            'status' => ['required', Rule::in(Equipamento::STATUSES)],
            'observacao' => ['nullable', 'string', 'max:500'],
        ], [
            'patrimonio.required' => 'O número de patrimônio é obrigatório.',
            'patrimonio.regex' => 'O número de patrimônio deve ter exatamente 4 dígitos (ex: 2136).',
            'patrimonio.unique' => 'Já existe um equipamento cadastrado com este número de patrimônio.',
            'clinica_id.required' => 'Escolha o local do equipamento: a Sede ou uma clínica.',
        ] + self::MENSAGENS_CLINICA);

        // Setor do prédio só existe na Sede; numa clínica, `pessoa` é a supervisora.
        $naSede = (bool) Clinica::whereKey($dados['clinica_id'])->value('sede');
        if ($naSede && blank($dados['setor'] ?? null)) {
            throw ValidationException::withMessages(['setor' => 'Informe o setor do prédio.']);
        }
        if (! $naSede && filled($dados['setor'] ?? null)) {
            throw ValidationException::withMessages(['setor' => 'Setor do prédio só vale para a Sede.']);
        }

        return ['setor' => $naSede ? $dados['setor'] : null] + $dados;
    }
}
