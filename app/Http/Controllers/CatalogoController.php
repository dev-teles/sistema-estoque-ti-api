<?php

namespace App\Http\Controllers;

use App\Exceptions\RegraNegocioException;
use App\Http\Resources\ItemResource;
use App\Models\Auditoria;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Catálogo de itens de TI (o "dicionário" do estoque). */
class CatalogoController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Item::with(['categoria:id,nome', 'estoque'])->orderBy('nome')->orderBy('id');

        if ($request->boolean('apenas_inativos')) {
            $query->onlyTrashed();
        } elseif ($request->boolean('incluir_inativos')) {
            $query->withTrashed();
        }
        if ($busca = $this->busca($request)) {
            $like = $this->termoLike($busca);
            $query->where(fn ($q) => $q->where('nome', 'like', $like)->orWhere('numero_serie', 'like', $like));
        }
        if ($categoria = $request->query('categoria_id')) {
            $query->where('categoria_id', (int) $categoria);
        }

        return ItemResource::collection($query->paginate($this->perPage($request)));
    }

    public function show(int $id): ItemResource
    {
        return new ItemResource(Item::withTrashed()->with(['categoria:id,nome', 'estoque'])->findOrFail($id));
    }

    public function store(Request $request): ItemResource
    {
        $dados = $this->validar($request);
        // Item novo numa categoria em auditoria entraria na contagem já começada.
        $this->recusarSeEmAuditoria((int) $dados['categoria_id']);

        $item = Item::create($dados)->refresh();

        return new ItemResource($item->load(['categoria:id,nome', 'estoque']));
    }

    public function update(Request $request, Item $item): ItemResource
    {
        $dados = $this->validar($request, parcial: true);
        // Sair da categoria auditada liberaria as saídas do item; entrar nela mudaria a contagem já começada.
        if (isset($dados['categoria_id']) && (int) $dados['categoria_id'] !== (int) $item->categoria_id) {
            $this->recusarSeEmAuditoria($item->categoria_id, (int) $dados['categoria_id']);
        }

        $item->update($dados);

        return new ItemResource($item->load(['categoria:id,nome', 'estoque']));
    }

    /** Soft delete (inativação). O histórico permanece intacto. */
    public function destroy(Item $item): JsonResponse
    {
        if (($item->loadMissing('estoque')->estoque?->saldo_reservado ?? 0) > 0) {
            throw new RegraNegocioException('Não é possível inativar um item com reservas pendentes.');
        }
        // Inativado, o item sumiria da contagem e da conferência, mas o ajuste dele sairia ao finalizar.
        $this->recusarSeEmAuditoria($item->categoria_id);

        $item->delete();

        return response()->json(['message' => 'Item inativado.']);
    }

    public function restore(int $id): ItemResource
    {
        $item = Item::onlyTrashed()->findOrFail($id);
        $this->recusarSeEmAuditoria($item->categoria_id);
        $item->restore();

        return new ItemResource($item->load(['categoria:id,nome', 'estoque']));
    }

    private function recusarSeEmAuditoria(int ...$categoriaIds): void
    {
        if (Auditoria::abertaEm(...$categoriaIds)) {
            throw new RegraNegocioException(
                'Categoria em auditoria: nenhum item pode entrar, sair ou ser inativado nela até a auditoria ser finalizada.',
                423
            );
        }
    }

    private function validar(Request $request, bool $parcial = false): array
    {
        $req = $parcial ? 'sometimes' : 'required';

        $d = $request->validate([
            'nome' => [$req, 'string', 'max:150'],
            'numero_serie' => ['nullable', 'digits:4'],
            'descricao' => ['nullable', 'string', 'max:255'],
            'categoria_id' => [$req, $this->existe('categorias')],
            'unidade_medida' => ['sometimes', 'string', 'max:20'],
            'quantidade_minima' => [$req, 'integer', 'min:0', 'max:'.self::MAX_QUANTIDADE],
            'lead_time_dias' => ['sometimes', 'integer', 'min:0', 'max:365'],
            // Aceita também `lead_time` (nome usado na documentação da API).
            'lead_time' => ['sometimes', 'integer', 'min:0', 'max:365'],
        ]);

        if (isset($d['lead_time']) && ! isset($d['lead_time_dias'])) {
            $d['lead_time_dias'] = $d['lead_time'];
        }
        unset($d['lead_time']);

        return $d;
    }
}
