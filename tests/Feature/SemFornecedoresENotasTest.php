<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Fornecedores e notas fiscais saíram do sistema: nenhuma rota, campo ou total fala deles. */
class SemFornecedoresENotasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(), 'jwt');
    }

    public function test_nao_ha_rotas_de_fornecedores_nem_de_notas_fiscais(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($rota) => $rota->uri());

        $this->assertEmpty($uris->filter(fn ($uri) => str_starts_with($uri, 'api/fornecedores')));
        $this->assertEmpty($uris->filter(fn ($uri) => str_starts_with($uri, 'api/notas-fiscais')));
        $this->getJson('/api/fornecedores')->assertNotFound();
        $this->getJson('/api/notas-fiscais')->assertNotFound();
    }

    public function test_entrada_ignora_numero_de_nota_fiscal(): void
    {
        $item = Item::create(['categoria_id' => Categoria::create(['nome' => 'Cabos'])->id, 'nome' => 'Cabo HDMI', 'quantidade_minima' => 0]);

        $resposta = $this->postJson('/api/estoque/entrada', ['item_id' => $item->id, 'quantidade' => 3, 'nota_fiscal_id' => 999])
            ->assertCreated();

        $this->assertArrayNotHasKey('nota_fiscal', $resposta->json('data'));
        $this->assertDatabaseHas('movimentacoes', ['item_id' => $item->id, 'quantidade' => 3, 'nota_fiscal_id' => null]);
        $this->assertArrayNotHasKey('nota_fiscal', $this->getJson('/api/movimentacoes')->json('data.0'));
    }

    public function test_fechamento_mensal_nao_conta_notas_fiscais(): void
    {
        $totais = $this->getJson('/api/relatorios/mensal')->assertOk()->json('data.totais');

        $this->assertArrayNotHasKey('notas_fiscais', $totais);
    }
}
