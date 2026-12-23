<?php

namespace App\Http\Controllers;

use App\Http\Resources\ReservaResource;
use App\Models\Clinica;
use App\Models\Item;
use App\Models\Movimentacao;
use App\Models\Reserva;
use App\Services\LedgerService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Fluxo de balcão de TI: reservas → entrega (saída) ou cancelamento. */
class ReservaController extends Controller
{
    public function __construct(private LedgerService $ledger) {}

    /** Por padrão lista apenas as pendentes; ?status=todas|entregue|cancelado para o histórico. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['status' => ['nullable', Rule::in(['reservado', 'entregue', 'cancelado', 'finalizadas', 'todas'])]]);

        $status = $request->query('status') ?: Reserva::STATUS_RESERVADO;
        $query = Reserva::with(['item', 'user', 'finalizador', 'clinica'])
            // Entregue cuja saída foi estornada depois: o item voltou ao estoque.
            ->withExists(['movimentacoes as saida_estornada' => fn ($q) => $q->where('tipo', Movimentacao::TIPO_SAIDA)->has('estornos')]);

        if ($status === 'finalizadas') {
            $query->whereIn('status', [Reserva::STATUS_ENTREGUE, Reserva::STATUS_CANCELADO]);
        } elseif ($status !== 'todas') {
            $query->where('status', $status);
        }
        if ($busca = $this->busca($request)) {
            $like = $this->termoLike($busca);
            $query->where(fn ($q) => $q->where('solicitante', 'like', $like)
                ->orWhereHas('item', fn ($i) => $i->where('nome', 'like', $like)));
        }

        match ($status) {
            Reserva::STATUS_RESERVADO => $query->oldest('id'),
            'todas' => $query->latest('id'),
            // Entregues e canceladas: a finalizada por último vem primeiro, mesmo que tenha sido criada antes.
            default => $query->latest('finalizada_em')->latest('id'),
        };

        return ReservaResource::collection($query->paginate($this->perPage($request)));
    }

    public function store(Request $request): ReservaResource
    {
        $dados = $this->dadosDaReserva($request);

        $reserva = $this->ledger->reservar(
            Item::findOrFail($dados['item_id']), (int) $dados['quantidade'],
            $dados['solicitante'], $dados['observacao'] ?? null, null, (int) $dados['clinica_id']
        );

        return new ReservaResource($reserva->load(['item', 'user', 'clinica']));
    }

    /** Só retiradas que ainda aguardam retirada; trocar item ou quantidade ajusta o saldo reservado. */
    public function update(Request $request, Reserva $reserva): ReservaResource
    {
        $dados = $this->dadosDaReserva($request, $reserva);

        $reserva = $this->ledger->editarReserva(
            $reserva, Item::findOrFail($dados['item_id']), (int) $dados['quantidade'],
            $dados['solicitante'], $dados['observacao'] ?? null, (int) $dados['clinica_id']
        );

        return new ReservaResource($reserva->load(['item', 'user', 'clinica']));
    }

    /** Mesmas regras para criar e para editar uma retirada. */
    private function dadosDaReserva(Request $request, ?Reserva $atual = null): array
    {
        // Retirada feita quando a clínica estava ativa continua editável (e entregável) sem trocar de clínica.
        $continuaNaClinica = $atual && (int) $request->input('clinica_id') === (int) $atual->clinica_id;

        $dados = $request->validate([
            'item_id' => ['required', $this->existe('itens', true)],
            'quantidade' => ['required', 'integer', 'min:1', 'max:1000000'],
            'solicitante' => ['required', 'string', 'max:150'],
            'clinica_id' => ['required', 'integer', $continuaNaClinica ? $this->existe('clinicas') : $this->clinicaAtiva()],
            'observacao' => ['nullable', 'string', 'max:255'],
        ], self::MENSAGENS_CLINICA);
        $this->recusarSetorForaDaSede((int) $dados['clinica_id'], $dados['solicitante'], 'solicitante');
        // A tela já fixa "Retirada na sala do TI" na Sede; a API garante o mesmo para quem a chama direto.
        $entregaNaClinica = str_starts_with(mb_strtolower(ltrim((string) ($dados['observacao'] ?? ''))), 'entrega na clínica');
        if ($entregaNaClinica && Clinica::whereKey($dados['clinica_id'])->value('sede')) {
            throw ValidationException::withMessages(['observacao' => 'Na Sede a retirada é sempre na sala do TI.']);
        }

        return $dados;
    }

    /** Sem `clinica_id`, usa a clínica da reserva; reservas do Auvo não têm e precisam informá-la. */
    public function confirmar(Request $request, Reserva $reserva): ReservaResource
    {
        $dados = $request->validate([
            'clinica_id' => ['nullable', 'integer', $this->clinicaAtiva()],
        ], self::MENSAGENS_CLINICA);

        $clinicaId = isset($dados['clinica_id']) ? (int) $dados['clinica_id'] : null;
        // Escolher a clínica na entrega (ex.: reserva do Auvo) segue a mesma regra de criar a retirada.
        $this->recusarSetorForaDaSede($clinicaId, $reserva->solicitante, 'clinica_id');

        return new ReservaResource(
            $this->ledger->confirmarReserva($reserva, $clinicaId)->load(['item', 'user', 'finalizador', 'clinica'])
        );
    }

    public function cancelar(Request $request, Reserva $reserva): ReservaResource
    {
        $dados = $request->validate(['justificativa' => ['nullable', 'string', 'max:500']]);

        return new ReservaResource(
            $this->ledger->cancelarReserva($reserva, $dados['justificativa'] ?? null)->load(['item', 'user', 'finalizador', 'clinica'])
        );
    }

    /** Desfaz um cancelamento feito por engano: reserva de novo a mesma quantidade. */
    public function reabrir(Reserva $reserva): ReservaResource
    {
        return new ReservaResource(
            $this->ledger->reabrirReserva($reserva)->load(['item', 'user', 'finalizador', 'clinica'])
        );
    }
}
