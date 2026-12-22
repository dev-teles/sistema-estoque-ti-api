<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Concerns\HasRowLevelSecurity;
use App\Models\Item;
use App\Models\LogAcesso;
use App\Models\Reserva;
use App\Models\User;
use App\Services\AuvoService;
use App\Services\LedgerService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuvoController extends Controller
{
    public function __construct(
        private AuvoService $auvo,
        private LedgerService $ledger,
    ) {}

    /**
     * GET /api/auvo/tarefas/{taskId}
     * Consulta os dados de uma tarefa no Auvo para preencher automaticamente a retirada/reserva.
     */
    public function buscarTarefa(int $taskId): JsonResponse
    {
        return response()->json([
            'data' => $this->auvo->buscarTarefa($taskId),
        ]);
    }

    /**
     * POST /api/webhooks/auvo
     * Recebe notificações de tarefas do Auvo e gera reserva automática no estoque de TI.
     */
    public function webhook(Request $request): JsonResponse
    {
        if (! auth('jwt')->check()) {
            $secret = (string) config('services.auvo.webhook_secret');
            $token = (string) $request->header('X-Auvo-Token');

            if ($secret === '' || $token === '' || ! hash_equals($secret, $token)) {
                LogAcesso::registrar('acesso_negado');

                return response()->json(['message' => 'Token de webhook inválido ou ausente.'], 401);
            }

            $operadorPadrao = User::where('ativo', true)->where('role', Role::Gestor)->orderBy('id')->first()
                ?? User::where('ativo', true)->orderBy('id')->firstOrFail();
            auth('jwt')->setUser($operadorPadrao);
            auth()->setUser($operadorPadrao);
            HasRowLevelSecurity::bindDbSession($operadorPadrao);
        }

        $dados = $request->validate([
            'taskID' => ['required', 'integer', 'min:1'],
            'customerDescription' => ['nullable', 'string', 'max:150'],
            'orientation' => ['nullable', 'string', 'max:255'],
            'item_id' => ['required', $this->existe('itens', true)],
            'quantidade' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);

        $item = Item::findOrFail($dados['item_id']);
        $cliente = $dados['customerDescription'] ?? 'Solicitante Auvo';
        $sufixo = " (Tarefa Auvo #{$dados['taskID']})";
        $solicitante = mb_substr($cliente, 0, 150 - mb_strlen($sufixo)).$sufixo; // coluna de 150 caracteres

        $buscarExistente = fn () => Reserva::where('auvo_task_id', $dados['taskID'])->where('item_id', $item->id)->first();

        // O Auvo reenvia notificações: a mesma tarefa + item devolve a reserva já criada.
        if ($existente = $buscarExistente()) {
            return $this->reservaExistente($existente);
        }

        try {
            $reserva = $this->ledger->reservar(
                $item,
                (int) ($dados['quantidade'] ?? 1),
                $solicitante,
                $dados['orientation'] ?? "Criado via Webhook Auvo (Tarefa #{$dados['taskID']})",
                (int) $dados['taskID']
            );
        } catch (UniqueConstraintViolationException $e) {
            // Dois envios simultâneos: o outro venceu a corrida.
            return $this->reservaExistente($buscarExistente() ?? throw $e);
        }

        return response()->json([
            'message' => 'Reserva criada a partir da tarefa do Auvo.',
            'reserva_id' => $reserva->id,
        ], 201);
    }

    private function reservaExistente(Reserva $reserva): JsonResponse
    {
        return response()->json([
            'message' => 'Reserva já registrada para esta tarefa do Auvo.',
            'reserva_id' => $reserva->id,
        ]);
    }
}
