<?php

namespace App\Services;

use App\Exceptions\RegraNegocioException;
use App\Models\Auditoria;
use App\Models\Estoque;
use App\Models\Item;
use App\Models\Movimentacao;
use App\Models\Reserva;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Único ponto do sistema de Estoque de TI que altera saldos.
 *
 * Cada operação:
 *  1. abre uma transação (ACID);
 *  2. bloqueia a linha de saldo do item (SELECT ... FOR UPDATE) evitando corridas;
 *  3. valida invariantes: saldo_fisico >= saldo_reservado >= 0;
 *  4. grava o lançamento imutável em `movimentacoes` com o saldo resultante.
 */
class LedgerService
{
    public function entrada(Item $item, int $quantidade, array $extra = []): Movimentacao
    {
        return DB::transaction(fn () => $this->lancar(
            $item, Movimentacao::TIPO_ENTRADA, $quantidade, +$quantidade, 0, $extra
        ));
    }

    /** `$extra['clinica_id']` é obrigatório, exceto para baixas por dano (defeito/descarte). */
    public function saida(Item $item, int $quantidade, string $motivo, array $extra = []): Movimentacao
    {
        if ($motivo !== 'dano' && empty($extra['clinica_id'])) {
            throw new RegraNegocioException('Informe a clínica ou a Sede para dar baixa.');
        }

        return DB::transaction(function () use ($item, $quantidade, $motivo, $extra) {
            $this->garantirSemAuditoria($item);

            return $this->lancar(
                $item, Movimentacao::TIPO_SAIDA, $quantidade, -$quantidade, 0,
                ['motivo' => $motivo] + $extra
            );
        });
    }

    /** Reservas do webhook do Auvo chegam sem clínica: ela é pedida na confirmação. */
    public function reservar(Item $item, int $quantidade, string $solicitante, ?string $observacao = null, ?int $auvoTaskId = null, ?int $clinicaId = null): Reserva
    {
        return DB::transaction(function () use ($item, $quantidade, $solicitante, $observacao, $auvoTaskId, $clinicaId) {
            $this->garantirSemAuditoria($item);

            $reserva = Reserva::forceCreate([
                'item_id' => $item->id,
                'user_id' => $this->userId(),
                'auvo_task_id' => $auvoTaskId,
                'clinica_id' => $clinicaId,
                'solicitante' => $solicitante,
                'quantidade' => $quantidade,
                'status' => Reserva::STATUS_RESERVADO,
                'observacao' => $observacao,
            ]);

            $this->lancar($item, Movimentacao::TIPO_RESERVA, $quantidade, 0, +$quantidade, [
                'reserva_id' => $reserva->id,
                'destino' => $solicitante,
            ]);

            return $reserva;
        });
    }

    /** Entrega física: converte a reserva em saída efetiva, na clínica informada ou na da própria reserva. */
    public function confirmarReserva(Reserva $reserva, ?int $clinicaId = null): Reserva
    {
        return DB::transaction(function () use ($reserva, $clinicaId) {
            $reserva = Reserva::whereKey($reserva->id)->lockForUpdate()->firstOrFail();
            $this->garantirReservaAberta($reserva);

            $clinicaId ??= $reserva->clinica_id;
            if (! $clinicaId) {
                throw new RegraNegocioException('Informe a clínica para confirmar a entrega.');
            }
            $item = Item::withTrashed()->findOrFail($reserva->item_id);
            $this->garantirSemAuditoria($item);

            $q = $reserva->quantidade;
            $this->lancar($item, Movimentacao::TIPO_SAIDA, $q, -$q, -$q, [
                'motivo' => 'consumo',
                'reserva_id' => $reserva->id,
                'destino' => $reserva->solicitante,
                'clinica_id' => $clinicaId,
            ]);

            $reserva->forceFill([
                'clinica_id' => $clinicaId,
                'status' => Reserva::STATUS_ENTREGUE,
                'finalizada_por' => $this->userId(),
                'finalizada_em' => now(),
            ])->save();

            return $reserva;
        });
    }

    /**
     * Edita uma retirada que ainda aguarda retirada. Trocar o item ou a quantidade vira lançamento novo
     * no histórico (reserva ou cancelamento de reserva); clínica, vínculo e forma de retirada mudam só na reserva.
     */
    public function editarReserva(Reserva $reserva, Item $item, int $quantidade, string $solicitante, ?string $observacao, int $clinicaId): Reserva
    {
        return DB::transaction(function () use ($reserva, $item, $quantidade, $solicitante, $observacao, $clinicaId) {
            $reserva = Reserva::whereKey($reserva->id)->lockForUpdate()->firstOrFail();
            if ($reserva->status !== Reserva::STATUS_RESERVADO) {
                throw new RegraNegocioException('Só dá para editar retiradas que ainda aguardam retirada.');
            }

            $anterior = $reserva->quantidade;
            if ((int) $reserva->item_id !== $item->id) {
                // Cada tarefa do Auvo tem no máximo uma retirada por item (chave única no banco).
                $repetido = $reserva->auvo_task_id && Reserva::where('auvo_task_id', $reserva->auvo_task_id)
                    ->where('item_id', $item->id)->whereKeyNot($reserva->id)->exists();
                if ($repetido) {
                    throw new RegraNegocioException("Esta tarefa do Auvo já tem uma retirada de \"{$item->nome}\". Escolha outro item.");
                }
                $antigo = Item::withTrashed()->findOrFail($reserva->item_id);
                $this->lancar($antigo, Movimentacao::TIPO_CANCELAMENTO_RESERVA, $anterior, 0, -$anterior, [
                    'reserva_id' => $reserva->id,
                    'justificativa' => "Retirada editada: item trocado por \"{$item->nome}\".",
                ]);
                $this->garantirSemAuditoria($item);
                $this->lancar($item, Movimentacao::TIPO_RESERVA, $quantidade, 0, +$quantidade, [
                    'reserva_id' => $reserva->id,
                    'destino' => $solicitante,
                ]);
            } elseif ($quantidade > $anterior) {
                $this->garantirSemAuditoria($item);
                $mais = $quantidade - $anterior;
                $this->lancar($item, Movimentacao::TIPO_RESERVA, $mais, 0, +$mais, [
                    'reserva_id' => $reserva->id,
                    'destino' => $solicitante,
                ]);
            } elseif ($quantidade < $anterior) {
                $menos = $anterior - $quantidade;
                $this->lancar($item, Movimentacao::TIPO_CANCELAMENTO_RESERVA, $menos, 0, -$menos, [
                    'reserva_id' => $reserva->id,
                    'justificativa' => "Retirada editada: quantidade de {$anterior} para {$quantidade}.",
                ]);
            }

            $reserva->forceFill([
                'item_id' => $item->id,
                'quantidade' => $quantidade,
                'solicitante' => $solicitante,
                'observacao' => $observacao,
                'clinica_id' => $clinicaId,
            ])->save();

            return $reserva;
        });
    }

    public function cancelarReserva(Reserva $reserva, ?string $justificativa = null): Reserva
    {
        return DB::transaction(function () use ($reserva, $justificativa) {
            $reserva = Reserva::whereKey($reserva->id)->lockForUpdate()->firstOrFail();
            $this->garantirReservaAberta($reserva);
            $item = Item::withTrashed()->findOrFail($reserva->item_id);

            $q = $reserva->quantidade;
            $this->lancar($item, Movimentacao::TIPO_CANCELAMENTO_RESERVA, $q, 0, -$q, [
                'reserva_id' => $reserva->id,
                'justificativa' => $justificativa,
            ]);

            $reserva->forceFill([
                'status' => Reserva::STATUS_CANCELADO,
                'finalizada_por' => $this->userId(),
                'finalizada_em' => now(),
            ])->save();

            return $reserva;
        });
    }

    /** Retirada cancelada por engano volta a aguardar retirada, reservando de novo a mesma quantidade. */
    public function reabrirReserva(Reserva $reserva): Reserva
    {
        return DB::transaction(function () use ($reserva) {
            $reserva = Reserva::whereKey($reserva->id)->lockForUpdate()->firstOrFail();
            if ($reserva->status !== Reserva::STATUS_CANCELADO) {
                throw new RegraNegocioException('Só retirada cancelada pode ser reaberta.');
            }
            $item = Item::find($reserva->item_id)
                ?? throw new RegraNegocioException('O item desta retirada foi inativado.');
            $this->garantirSemAuditoria($item);

            $q = $reserva->quantidade;
            $this->lancar($item, Movimentacao::TIPO_RESERVA, $q, 0, +$q, [
                'reserva_id' => $reserva->id,
                'destino' => $reserva->solicitante,
            ]);

            $reserva->forceFill(['status' => Reserva::STATUS_RESERVADO, 'finalizada_por' => null, 'finalizada_em' => null])->save();

            return $reserva;
        });
    }

    /** Reverte integralmente uma entrada ou saída anterior. */
    public function estornarMovimentacao(Movimentacao $original, string $justificativa): Movimentacao
    {
        return DB::transaction(function () use ($original, $justificativa) {
            $original = Movimentacao::whereKey($original->id)->lockForUpdate()->firstOrFail();

            if (! in_array($original->tipo, [Movimentacao::TIPO_ENTRADA, Movimentacao::TIPO_SAIDA], true)) {
                throw new RegraNegocioException('Apenas movimentações de entrada ou saída podem ser estornadas.');
            }
            if (Movimentacao::where('movimentacao_estornada_id', $original->id)->exists()) {
                throw new RegraNegocioException('Esta movimentação já foi estornada.');
            }

            $item = Item::withTrashed()->findOrFail($original->item_id);
            $this->garantirSemAuditoria($item);

            return $this->lancar(
                $item, Movimentacao::TIPO_ESTORNO, $original->quantidade, -$original->delta_fisico, 0,
                [
                    'movimentacao_estornada_id' => $original->id,
                    'justificativa' => $justificativa,
                    'clinica_id' => $original->clinica_id,
                ]
            );
        });
    }

    /** Ajuste gerado ao finalizar a auditoria de estoque (ignora o bloqueio da própria auditoria). */
    public function ajusteAuditoria(Item $item, int $delta, Auditoria $auditoria): Movimentacao
    {
        return DB::transaction(fn () => $this->lancar(
            $item, Movimentacao::TIPO_AJUSTE_AUDITORIA, abs($delta), $delta, 0, [
                'auditoria_id' => $auditoria->id,
                'justificativa' => "Reconciliação da auditoria #{$auditoria->id}",
            ]
        ));
    }

    /** Bloqueia o saldo do item para atualização dentro da transação corrente. */
    public function bloquearSaldo(Item $item): Estoque
    {
        return Estoque::where('item_id', $item->id)->lockForUpdate()->first()
            ?? Estoque::forceCreate(['item_id' => $item->id, 'saldo_fisico' => 0, 'saldo_reservado' => 0]);
    }

    private function lancar(Item $item, string $tipo, int $quantidade, int $deltaFisico, int $deltaReservado, array $extra = []): Movimentacao
    {
        if ($quantidade <= 0) {
            throw new RegraNegocioException('A quantidade deve ser maior que zero.');
        }

        $estoque = $this->bloquearSaldo($item);

        $novoFisico = $estoque->saldo_fisico + $deltaFisico;
        $novoReservado = $estoque->saldo_reservado + $deltaReservado;

        if ($novoFisico < 0 || $novoReservado < 0 || $novoReservado > $novoFisico) {
            throw new RegraNegocioException(
                "Saldo insuficiente para \"{$item->nome}\". Disponível: {$estoque->saldo_disponivel}, físico: {$estoque->saldo_fisico}.",
                422,
                ['saldo_fisico' => $estoque->saldo_fisico, 'saldo_disponivel' => $estoque->saldo_disponivel]
            );
        }

        $estoque->forceFill(['saldo_fisico' => $novoFisico, 'saldo_reservado' => $novoReservado])->save();

        return Movimentacao::forceCreate(array_merge([
            'item_id' => $item->id,
            'user_id' => $this->userId(),
            'tipo' => $tipo,
            'quantidade' => $quantidade,
            'delta_fisico' => $deltaFisico,
            'delta_reservado' => $deltaReservado,
            'saldo_fisico_apos' => $novoFisico,
            'saldo_reservado_apos' => $novoReservado,
        ], $extra));
    }

    private function garantirSemAuditoria(Item $item): void
    {
        if (Auditoria::abertaEm($item->categoria_id)) {
            throw new RegraNegocioException(
                'Esta categoria está em auditoria: saídas, retiradas e estornos ficam bloqueados até a auditoria ser finalizada.',
                423
            );
        }
    }

    private function garantirReservaAberta(Reserva $reserva): void
    {
        if ($reserva->status !== Reserva::STATUS_RESERVADO) {
            throw new RegraNegocioException($reserva->status === Reserva::STATUS_ENTREGUE
                ? 'Esta retirada já foi entregue.'
                : 'Esta retirada já foi cancelada.');
        }
    }

    private function userId(): int
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            throw new RegraNegocioException('Usuário não autenticado.', 401);
        }

        return $user->id;
    }
}
