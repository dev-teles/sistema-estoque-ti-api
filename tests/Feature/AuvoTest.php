<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Item;
use App\Models\Reserva;
use App\Models\User;
use App\Services\AuvoService;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use ReflectionMethod;
use Tests\TestCase;

class AuvoTest extends TestCase
{
    use RefreshDatabase;

    private function opcoesHttp(): array
    {
        /** @var PendingRequest $http */
        $http = (new ReflectionMethod(AuvoService::class, 'http'))->invoke(new AuvoService);

        return $http->getOptions();
    }

    public function test_certificado_tls_e_sempre_verificado(): void
    {
        $this->assertTrue($this->opcoesHttp()['verify'] ?? true);

        config(['services.auvo.ca_bundle' => 'C:/certs/ca.crt']);
        $this->assertSame('C:/certs/ca.crt', $this->opcoesHttp()['verify']);
    }

    public function test_dados_ficticios_so_existem_fora_de_producao(): void
    {
        config(['services.auvo.key' => null, 'services.auvo.token' => null]);
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');

        $this->getJson('/api/auvo/tarefas/123')->assertOk()->assertJsonPath('data.modo_demo', true);

        $this->app['env'] = 'production';
        $resposta = $this->withHeader('X-Forwarded-Proto', 'https')->getJson('/api/auvo/tarefas/123');
        $this->app['env'] = 'testing';

        $resposta->assertStatus(503)->assertJsonMissingPath('data');
    }

    public function test_webhook_repetido_nao_duplica_a_reserva(): void
    {
        config(['services.auvo.webhook_secret' => 'segredo-de-teste']);
        User::factory()->admin()->create(); // o webhook registra em nome de um Operador de TI, não do admin
        $operador = User::factory()->gestor()->create();
        $categoria = Categoria::create(['nome' => 'Periféricos']);
        $itens = collect(['Mouse', 'Teclado'])->map(fn ($nome) => Item::create(['categoria_id' => $categoria->id, 'nome' => $nome, 'quantidade_minima' => 1]));
        $this->actingAs($operador, 'jwt');
        $itens->each(fn ($item) => app(LedgerService::class)->entrada($item, 10));

        $enviar = function (int $tarefa, Item $item) {
            $this->app['auth']->forgetGuards();

            return $this->withHeader('X-Auvo-Token', 'segredo-de-teste')
                ->postJson('/api/webhooks/auvo', ['taskID' => $tarefa, 'item_id' => $item->id, 'quantidade' => 2]);
        };

        $id = $enviar(77, $itens[0])->assertCreated()->json('reserva_id');
        $enviar(77, $itens[0])->assertOk()->assertJsonPath('reserva_id', $id);
        $this->assertSame(1, Reserva::count());
        $this->assertSame($operador->id, Reserva::first()->user_id);
        $this->assertSame(2, $itens[0]->estoque()->first()->saldo_reservado);

        // Outro item da mesma tarefa, ou outra tarefa, continua a gerar reserva.
        $enviar(77, $itens[1])->assertCreated();
        $enviar(78, $itens[0])->assertCreated();
        $this->assertSame(3, Reserva::count());
    }
}
