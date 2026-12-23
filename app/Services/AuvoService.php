<?php

namespace App\Services;

use App\Exceptions\RegraNegocioException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AuvoService
{
    private string $baseUrl;

    private ?string $apiKey;

    private ?string $apiToken;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.auvo.url', 'https://api.auvo.com.br/v2'), '/');
        $this->apiKey = config('services.auvo.key');
        $this->apiToken = config('services.auvo.token');
    }

    public function credenciaisConfiguradas(): bool
    {
        return ! empty($this->apiKey) && ! empty($this->apiToken);
    }

    private function http(): PendingRequest
    {
        return Http::timeout(15)->withOptions(['verify' => config('services.auvo.ca_bundle') ?: true]);
    }

    /** Autentica na API v2 do Auvo e armazena o accessToken em cache por 25 minutos. */
    public function getToken(): string
    {
        return Cache::remember('auvo_access_token', now()->addMinutes(25), function () {
            try {
                $response = $this->http()->get("{$this->baseUrl}/login/", [
                    'apiKey' => $this->apiKey,
                    'apiToken' => $this->apiToken,
                ]);
            } catch (\Throwable) {
                throw new RegraNegocioException('Serviço de integração externa indisponível no momento.', 503);
            }

            $token = $response->json('result.accessToken');
            if ($response->failed() || ! $token) {
                throw new RegraNegocioException('Falha ao autenticar no serviço externo.', 502);
            }

            return (string) $token;
        });
    }

    /** GET autenticado; se o token em cache foi recusado (401), autentica de novo uma vez. */
    private function consultar(string $caminho): Response
    {
        $buscar = function () use ($caminho) {
            $token = $this->getToken();

            try {
                return $this->http()->withToken($token)->get("{$this->baseUrl}/{$caminho}");
            } catch (\Throwable) {
                throw new RegraNegocioException('Serviço de integração externa indisponível no momento.', 503);
            }
        };

        $resposta = $buscar();
        if ($resposta->status() === 401) {
            Cache::forget('auvo_access_token');
            $resposta = $buscar();
        }

        return $resposta;
    }

    /**
     * Busca um Chamado (/tickets/{id}) ou Tarefa (/tasks/{id}) no Auvo pelo ID.
     */
    public function buscarTarefa(int $id): array
    {
        if (! $this->credenciaisConfiguradas()) {
            // Dados fictícios só em desenvolvimento: em produção seriam gravados como solicitantes reais.
            if (! app()->environment(['local', 'testing'])) {
                throw new RegraNegocioException('Integração com o Auvo não configurada. Preencha os dados manualmente.', 503);
            }

            $exemplos = [
                0 => ['solicitante' => 'Lucas Almeida', 'resumo' => 'Substituição de periféricos na estação de trabalho'],
                1 => ['solicitante' => 'Mariana Costa', 'resumo' => 'Instalação de ponto de rede e patch cord Cat6'],
                2 => ['solicitante' => 'Roberto Mendes', 'resumo' => 'Upgrade de SSD NVMe e memória RAM'],
                3 => ['solicitante' => 'Fernanda Oliveira', 'resumo' => 'Troca de headset USB para atendimento'],
            ];
            $exemplo = $exemplos[$id % count($exemplos)];

            return [
                'task_id' => $id,
                'solicitante' => "{$exemplo['solicitante']} (Chamado Auvo #{$id})",
                'orientacao' => $exemplo['resumo'],
                'tecnico' => 'Suporte TI',
                'data_tarefa' => now()->toDateString(),
                'modo_demo' => true,
            ];
        }

        // 1. Tenta primeiro buscar como Chamado / Ticket (/tickets/{id}) do Auvo Desk
        $ticketResp = $this->consultar("tickets/{$id}");

        if ($ticketResp->successful() && $ticketResp->json('result.id')) {
            $t = $ticketResp->json('result');
            $solicitanteNome = trim((string) (($t['requesterName'] ?? '') ?: ($t['customerName'] ?? '') ?: ($t['userResponsableName'] ?? '') ?: 'Solicitante Auvo'));
            $titulo = trim((string) ($t['title'] ?? ''));

            return [
                'task_id' => (int) $t['id'],
                'solicitante' => "{$solicitanteNome} (Chamado Auvo #{$id})",
                'orientacao' => mb_substr($titulo, 0, 250),
                'tecnico' => $t['userResponsableName'] ?? null,
                'data_tarefa' => $t['creationDate'] ?? null,
                'modo_demo' => false,
            ];
        }

        // 2. Fallback: busca como Tarefa (/tasks/{id})
        $taskResp = $this->consultar("tasks/{$id}");

        if ($taskResp->successful() && $taskResp->json('result.taskID')) {
            $r = $taskResp->json('result');
            $cliente = trim((string) (($r['customerDescription'] ?? '') ?: ($r['customerName'] ?? '') ?: ($r['userToName'] ?? '') ?: 'Solicitante Auvo'));

            return [
                'task_id' => (int) $r['taskID'],
                'solicitante' => "{$cliente} (Tarefa Auvo #{$id})",
                'orientacao' => mb_substr((string) ($r['orientation'] ?? ''), 0, 250),
                'tecnico' => $r['userToName'] ?? null,
                'data_tarefa' => $r['taskDate'] ?? null,
                'modo_demo' => false,
            ];
        }

        throw new RegraNegocioException("Chamado ou Tarefa #{$id} não encontrado no Auvo.", 404);
    }
}
