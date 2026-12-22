<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Clinica;
use App\Models\Equipamento;
use App\Models\Fornecedor;
use App\Models\Item;
use App\Models\NotaFiscal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Toda rota restrita recusa quem não tem o perfil. */
class PerfisTest extends TestCase
{
    use RefreshDatabase;

    private const SO_ADMIN = [
        'GET usuarios', 'POST usuarios', 'PUT usuarios/{usuario}', 'GET logs-acesso',
    ];

    private const GESTOR_E_ADMIN = [
        'POST categorias', 'PUT categorias/{categoria}',
        'POST fornecedores', 'PUT fornecedores/{fornecedor}',
        'POST clinicas', 'PUT clinicas/{clinica}',
        'GET notas-fiscais', 'GET notas-fiscais/{notaFiscal}', 'POST notas-fiscais',
        'POST catalogo', 'PUT catalogo/{item}', 'DELETE catalogo/{item}', 'POST catalogo/{id}/restaurar',
        'POST estoque/estorno',
        'DELETE equipamentos/{equipamento}', 'POST equipamentos/importar/previa', 'POST equipamentos/importar',
        'POST auditorias/iniciar', 'GET auditorias/{auditoria}/reconciliacao', 'POST auditorias/{auditoria}/finalizar',
        'GET relatorios/mensal', 'GET relatorios/criticos',
    ];

    public static function acessosNegados(): array
    {
        $casos = [];
        foreach (self::SO_ADMIN as $rota) {
            $casos["operador: $rota"] = ['operador', $rota];
            $casos["gestor: $rota"] = ['gestor', $rota];
        }
        foreach (self::GESTOR_E_ADMIN as $rota) {
            $casos["operador: $rota"] = ['operador', $rota];
        }

        return $casos;
    }

    #[DataProvider('acessosNegados')]
    public function test_perfil_sem_permissao_recebe_403(string $perfil, string $rota): void
    {
        $ids = $this->criarRegistros();
        $this->actingAs(User::factory()->create(['role' => $perfil]), 'jwt');

        [$metodo, $caminho] = explode(' ', $rota);
        $this->json($metodo, '/api/'.strtr($caminho, $ids))->assertForbidden();

        $this->assertDatabaseHas('logs_acesso', ['evento' => 'acesso_negado']);
    }

    /** Uma rota restrita nova, ou uma que perca a restrição, precisa ser refletida nas listas acima. */
    public function test_listas_cobrem_todas_as_rotas_restritas(): void
    {
        $restritas = [];
        foreach (Route::getRoutes() as $rota) {
            foreach ($rota->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'role:')) {
                    $restritas[$rota->methods()[0].' '.substr($rota->uri(), 4)] = $middleware;
                }
            }
        }

        $esperadas = array_fill_keys(self::SO_ADMIN, 'role:admin') + array_fill_keys(self::GESTOR_E_ADMIN, 'role:admin,gestor');
        ksort($restritas);
        ksort($esperadas);

        $this->assertSame($esperadas, $restritas);
    }

    /** Com o registro ausente a resposta seria 404, e o teste não provaria nada sobre o perfil. */
    private function criarRegistros(): array
    {
        $admin = User::factory()->admin()->create();
        $categoria = Categoria::create(['nome' => 'Periféricos']);
        $item = Item::create(['categoria_id' => $categoria->id, 'nome' => 'Mouse', 'quantidade_minima' => 0]);
        $fornecedor = Fornecedor::create(['nome' => 'Loja', 'cnpj' => '12345678000190']);
        $nota = NotaFiscal::forceCreate(['fornecedor_id' => $fornecedor->id, 'user_id' => $admin->id, 'numero' => '1', 'serie' => '', 'data_emissao' => '2026-01-01']);
        $equipamento = Equipamento::create(['tipo' => 'notebook', 'modelo' => 'Dell', 'patrimonio' => '2136', 'setor' => 'RH', 'status' => 'em_uso']);
        $auditoria = Auditoria::forceCreate(['categoria_id' => $categoria->id, 'iniciada_por' => $admin->id, 'status' => Auditoria::STATUS_EM_ANDAMENTO]);

        return [
            '{usuario}' => $admin->id,
            '{categoria}' => $categoria->id,
            '{item}' => $item->id,
            '{id}' => $item->id,
            '{fornecedor}' => $fornecedor->id,
            '{notaFiscal}' => $nota->id,
            '{equipamento}' => $equipamento->id,
            '{auditoria}' => $auditoria->id,
            '{clinica}' => Clinica::where('sede', true)->value('id'),
        ];
    }
}
