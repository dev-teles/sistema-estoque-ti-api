<?php

namespace App\Http\Controllers;

use App\Models\Clinica;
use App\Models\Item;
use App\Models\Movimentacao;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RelatorioController extends Controller
{
    /**
     * Fechamento mensal: ?mes=YYYY-MM
     * Por item: saldo inicial, entradas, consumo, baixas por dano, ajustes/estornos e saldo final.
     * `por_clinica`: quantidade baixada por clínica e item (uso e transferência, sem as saídas estornadas).
     */
    public function mensal(Request $request): JsonResponse
    {
        $request->validate(['mes' => ['nullable', 'date_format:Y-m']], ['mes.date_format' => 'Informe o mês no formato AAAA-MM (ex: 2026-12).']);

        $fuso = config('estoque.fuso_horario');
        $inicio = CarbonImmutable::createFromFormat('Y-m-d', ($request->query('mes') ?? now($fuso)->format('Y-m')).'-01', $fuso)->startOfDay();
        $fim = $inicio->endOfMonth();
        // Limites do mês local convertidos para UTC, como `created_at` é gravado.
        [$inicioUtc, $fimUtc] = [$inicio->utc(), $fim->utc()];

        // Saldo inicial = saldo após o último lançamento anterior ao mês (ids são cronológicos: append-only).
        $saldosIniciais = Movimentacao::query()
            ->whereIn('id', Movimentacao::query()->selectRaw('MAX(id)')->where('created_at', '<', $inicioUtc)->groupBy('item_id'))
            ->pluck('saldo_fisico_apos', 'item_id');

        // Lançamento estornado dentro do próprio mês: ele e o estorno se anulam e ficam fora do fechamento.
        // Estorno feito em mês posterior entra como ajuste daquele mês, e o mês já fechado não muda.
        $estornosDoMes = Movimentacao::query()
            ->where('tipo', Movimentacao::TIPO_ESTORNO)
            ->whereBetween('created_at', [$inicioUtc, $fimUtc])
            ->whereHas('estornada', fn ($q) => $q->whereBetween('created_at', [$inicioUtc, $fimUtc]))
            ->get(['id', 'movimentacao_estornada_id']);
        $anulados = $estornosDoMes->pluck('id')->merge($estornosDoMes->pluck('movimentacao_estornada_id'))->all();

        $agregados = Movimentacao::query()
            ->whereBetween('created_at', [$inicioUtc, $fimUtc])
            ->whereNotIn('id', $anulados)
            ->groupBy('item_id')
            ->selectRaw(
                'item_id,
                SUM(CASE WHEN tipo = ? THEN delta_fisico ELSE 0 END) AS entradas,
                SUM(CASE WHEN tipo = ? AND (motivo IS NULL OR motivo <> ?) THEN -delta_fisico ELSE 0 END) AS consumo,
                SUM(CASE WHEN tipo = ? AND motivo = ? THEN -delta_fisico ELSE 0 END) AS baixas_dano,
                SUM(CASE WHEN tipo IN (?, ?) THEN delta_fisico ELSE 0 END) AS ajustes,
                SUM(CASE WHEN tipo = ? THEN quantidade * COALESCE(valor_unitario, 0) ELSE 0 END) AS valor_entradas',
                [
                    Movimentacao::TIPO_ENTRADA,
                    Movimentacao::TIPO_SAIDA, 'dano',
                    Movimentacao::TIPO_SAIDA, 'dano',
                    Movimentacao::TIPO_ESTORNO, Movimentacao::TIPO_AJUSTE_AUDITORIA,
                    Movimentacao::TIPO_ENTRADA,
                ]
            )
            ->get()->keyBy('item_id');

        $linhas = Item::withTrashed()->with('categoria:id,nome')->orderBy('nome')->get()
            ->map(function (Item $item) use ($saldosIniciais, $agregados) {
                $a = $agregados->get($item->id);
                $inicial = (int) ($saldosIniciais[$item->id] ?? 0);
                $entradas = (int) ($a->entradas ?? 0);
                $consumo = (int) ($a->consumo ?? 0);
                $dano = (int) ($a->baixas_dano ?? 0);
                $ajustes = (int) ($a->ajustes ?? 0);

                return [
                    'item_id' => $item->id,
                    'nome' => $item->nome,
                    'categoria' => $item->categoria?->nome,
                    'unidade_medida' => $item->unidade_medida,
                    'saldo_inicial' => $inicial,
                    'entradas' => $entradas,
                    'consumo' => $consumo,
                    'baixas_dano' => $dano,
                    'ajustes' => $ajustes,
                    'saldo_final' => $inicial + $entradas - $consumo - $dano + $ajustes,
                    'valor_entradas' => round((float) ($a->valor_entradas ?? 0), 2),
                    '_relevante' => $item->deleted_at === null || $a !== null || $inicial > 0,
                ];
            })
            ->filter(fn ($l) => $l['_relevante'])
            ->map(fn ($l) => collect($l)->except('_relevante')->all())
            ->values();

        $porClinica = $this->consumoPorClinica($inicioUtc, $fimUtc, $anulados);

        return response()->json(['data' => [
            'mes' => $inicio->format('Y-m'),
            'periodo' => ['inicio' => $inicio->toDateString(), 'fim' => $fim->toDateString()],
            'totais' => [
                'saldo_inicial' => $linhas->sum('saldo_inicial'),
                'entradas' => $linhas->sum('entradas'),
                'consumo' => $linhas->sum('consumo'),
                'baixas_dano' => $linhas->sum('baixas_dano'),
                'ajustes' => $linhas->sum('ajustes'),
                'saldo_final' => $linhas->sum('saldo_final'),
                'valor_entradas' => round($linhas->sum('valor_entradas'), 2),
            ],
            'itens' => $linhas,
            'por_clinica' => $porClinica,
        ]]);
    }

    /** Ordem: Sede, demais clínicas por nome e "Não informada" (baixas anteriores às clínicas) por último. */
    private function consumoPorClinica(CarbonImmutable $inicioUtc, CarbonImmutable $fimUtc, array $anulados): array
    {
        $somas = Movimentacao::query()
            ->where('tipo', Movimentacao::TIPO_SAIDA)
            ->whereIn('motivo', ['consumo', 'transferencia'])
            ->whereNotIn('id', $anulados)
            ->whereBetween('created_at', [$inicioUtc, $fimUtc])
            ->groupBy('clinica_id', 'item_id')
            ->selectRaw('clinica_id, item_id, SUM(-delta_fisico) AS quantidade')
            ->get();

        $clinicas = Clinica::whereIn('id', $somas->pluck('clinica_id')->filter())->get()->keyBy('id');
        $itens = Item::withTrashed()->whereIn('id', $somas->pluck('item_id'))->get()->keyBy('id');

        return $somas
            ->map(function ($linha) use ($clinicas, $itens) {
                $clinica = $linha->clinica_id ? $clinicas->get($linha->clinica_id) : null;
                $item = $itens->get($linha->item_id);

                return [
                    'clinica_id' => $clinica?->id,
                    'clinica' => $clinica?->nome ?? 'Não informada',
                    'item_id' => $item->id,
                    'item' => $item->nome,
                    'unidade_medida' => $item->unidade_medida,
                    'quantidade' => (int) $linha->quantidade,
                    '_ordem' => [$clinica ? ($clinica->sede ? 0 : 1) : 2, mb_strtolower($clinica?->nome ?? ''), mb_strtolower($item->nome)],
                ];
            })
            ->sortBy('_ordem')
            ->map(fn ($l) => collect($l)->except('_ordem')->all())
            ->values()
            ->all();
    }

    /**
     * Itens no/abaixo do ponto de pedido.
     * ponto_pedido = quantidade_minima + ceil(consumo_medio_diario(30d) × lead_time_dias)
     */
    public function criticos(Request $request): JsonResponse
    {
        $janela = 30;

        $consumo = Movimentacao::query()
            ->where('tipo', Movimentacao::TIPO_SAIDA)
            ->whereDoesntHave('estornos') // saída lançada por engano não é consumo
            ->where('created_at', '>=', now()->subDays($janela))
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(-delta_fisico) AS total')
            ->pluck('total', 'item_id');

        $itens = Item::with(['categoria:id,nome', 'estoque'])->orderBy('nome')->get()
            ->map(function (Item $item) use ($consumo, $janela) {
                $consumido = (int) ($consumo[$item->id] ?? 0);
                $diario = $consumido / $janela;
                $disponivel = $item->estoque?->saldo_disponivel ?? 0;
                $pontoPedido = $item->quantidade_minima + (int) ceil($consumido * $item->lead_time_dias / $janela);

                return [
                    'item_id' => $item->id,
                    'nome' => $item->nome,
                    'categoria' => $item->categoria?->nome,
                    'unidade_medida' => $item->unidade_medida,
                    'saldo_fisico' => $item->estoque?->saldo_fisico ?? 0,
                    'saldo_disponivel' => $disponivel,
                    'quantidade_minima' => $item->quantidade_minima,
                    'lead_time_dias' => $item->lead_time_dias,
                    'consumo_medio_diario' => round($diario, 2),
                    'ponto_pedido' => $pontoPedido,
                    'dias_cobertura' => $diario > 0 ? (int) floor($disponivel * $janela / $consumido) : null,
                    'sugestao_compra' => max(0, $pontoPedido * 2 - $disponivel),
                    'status_reposicao' => $item->estoque?->statusReposicao($item->quantidade_minima) ?? 'critico',
                ];
            })
            // Sem mínimo e sem consumo (ponto de pedido 0), não há o que comprar.
            ->filter(fn ($l) => $l['saldo_disponivel'] <= $l['ponto_pedido'] && $l['sugestao_compra'] > 0)
            ->sortBy(fn ($l) => [$l['saldo_disponivel'] > 0 ? 1 : 0, $l['dias_cobertura'] ?? PHP_INT_MAX])
            ->values();

        return response()->json(['data' => $itens, 'janela_consumo_dias' => $janela]);
    }
}
