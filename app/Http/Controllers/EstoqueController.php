<?php

namespace App\Http\Controllers;

use App\Http\Resources\EstoqueResource;
use App\Http\Resources\MovimentacaoResource;
use App\Models\Estoque;
use App\Models\Item;
use App\Models\Movimentacao;
use App\Services\LedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Estoque físico de TI e lançamentos operacionais (entrada, saída, estorno). */
class EstoqueController extends Controller
{
    public function __construct(private LedgerService $ledger) {}

    /** Inventário atual paginado: ?search=&categoria_id=&status=regular|alerta|critico&sort=nome|saldo|status */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', Rule::in([Estoque::STATUS_REGULAR, Estoque::STATUS_ALERTA, Estoque::STATUS_CRITICO])],
            'sort' => ['nullable', Rule::in(['nome', 'saldo', 'status'])],
        ]);

        $query = Estoque::ativos()->with('item.categoria');

        if ($busca = $this->busca($request)) {
            $like = $this->termoLike($busca);
            $query->where(fn ($q) => $q->where('itens.nome', 'like', $like)->orWhere('itens.numero_serie', 'like', $like));
        }
        if ($categoria = $request->query('categoria_id')) {
            $query->where('itens.categoria_id', (int) $categoria);
        }
        if ($status = $request->query('status')) {
            $query->whereRaw(Estoque::statusSql().' = ?', [$status]);
        }

        match ($request->query('sort', 'nome')) {
            'saldo' => $query->orderByRaw('(CAST(estoques.saldo_fisico AS SIGNED) - CAST(estoques.saldo_reservado AS SIGNED)) asc'),
            'status' => $query->orderByRaw('CASE '.Estoque::statusSql()." WHEN 'critico' THEN 0 WHEN 'alerta' THEN 1 ELSE 2 END"),
            default => $query->orderBy('itens.nome'),
        };
        $query->orderBy('estoques.id'); // desempate: sem ele, a paginação pode repetir ou pular itens

        return EstoqueResource::collection($query->paginate($this->perPage($request)));
    }

    public function entrada(Request $request): MovimentacaoResource
    {
        $dados = $request->validate([
            'item_id' => ['required', $this->existe('itens', true)],
            'quantidade' => ['required', 'integer', 'min:1', 'max:1000000'],
            'nota_fiscal_id' => ['nullable', $this->existe('notas_fiscais')],
            'valor_unitario' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_VALOR],
            'justificativa' => ['nullable', 'string', 'max:500'],
        ]);

        $mov = $this->ledger->entrada(Item::findOrFail($dados['item_id']), (int) $dados['quantidade'], [
            'nota_fiscal_id' => $dados['nota_fiscal_id'] ?? null,
            'valor_unitario' => $dados['valor_unitario'] ?? null,
            'justificativa' => $dados['justificativa'] ?? null,
        ]);

        return new MovimentacaoResource($mov->load(['item', 'user', 'clinica']));
    }

    public function saida(Request $request): MovimentacaoResource
    {
        $dados = $request->validate([
            'item_id' => ['required', $this->existe('itens', true)],
            'quantidade' => ['required', 'integer', 'min:1', 'max:1000000'],
            'motivo' => ['required', Rule::in(['consumo', 'transferencia', 'dano'])],
            // A clínica (ou a Sede) é o destino: só a baixa por dano dispensa.
            'clinica_id' => ['nullable', 'required_unless:motivo,dano', 'integer', $this->clinicaAtiva()],
            'destino' => ['nullable', 'string', 'max:150'],
            'justificativa' => ['nullable', 'required_if:motivo,dano', 'string', 'max:500'],
        ], self::MENSAGENS_CLINICA);
        $this->recusarSetorForaDaSede($dados['clinica_id'] ?? null, $dados['destino'] ?? null, 'destino');

        $mov = $this->ledger->saida(Item::findOrFail($dados['item_id']), (int) $dados['quantidade'], $dados['motivo'], [
            'clinica_id' => isset($dados['clinica_id']) ? (int) $dados['clinica_id'] : null,
            'destino' => $dados['destino'] ?? null,
            'justificativa' => $dados['justificativa'] ?? null,
        ]);

        return new MovimentacaoResource($mov->load(['item', 'user', 'clinica']));
    }

    /** Estorno justificado: reverte integralmente uma entrada ou saída anterior. */
    public function estorno(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'movimentacao_id' => ['required', $this->existe('movimentacoes')],
            'justificativa' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $mov = $this->ledger->estornarMovimentacao(
            Movimentacao::findOrFail($dados['movimentacao_id']),
            $dados['justificativa']
        );

        return (new MovimentacaoResource($mov->load(['item', 'user', 'clinica'])))->response()->setStatusCode(201);
    }
}
