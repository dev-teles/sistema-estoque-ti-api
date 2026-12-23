<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Clinica;
use App\Models\Item;
use App\Models\Reserva;
use App\Models\User;
use App\Services\JwtService;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RobustezTest extends TestCase
{
    use RefreshDatabase;

    private function item(array $dados = []): Item
    {
        return Item::create($dados + [
            'categoria_id' => Categoria::firstOrCreate(['nome' => 'Periféricos'])->id,
            'nome' => 'Mouse USB',
            'quantidade_minima' => 0,
        ]);
    }

    #[DataProvider('listagensComBusca')]
    public function test_busca_enviada_como_lista_nao_derruba_a_listagem(string $rota): void
    {
        $this->actingAs(User::factory()->admin()->create(), 'jwt');

        $this->getJson("/api/{$rota}?search[]=mouse")->assertOk();
    }

    public static function listagensComBusca(): array
    {
        return [['catalogo'], ['estoque'], ['reservas'], ['usuarios']];
    }

    public function test_textos_enviados_como_lista_sao_recusados_na_validacao(): void
    {
        $this->postJson('/api/auth/login', ['email' => ['a@a.com'], 'password' => 'x'])->assertStatus(422);

        $this->actingAs(User::factory()->admin()->create(), 'jwt');
        $this->postJson('/api/clinicas', ['nome' => ['SupraMed']])->assertStatus(422);
    }

    public function test_login_com_email_enorme_e_recusado_sem_erro_interno(): void
    {
        $email = str_repeat('a', 60).'@'.implode('.', array_fill(0, 4, str_repeat('b', 40))).'.com';

        $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'x'])->assertStatus(422);
    }

    public function test_login_funciona_com_a_sessao_de_outro_utilizador_ainda_ativa(): void
    {
        $operador = User::factory()->gestor()->create();
        $outro = User::factory()->gestor()->create();
        $token = $this->tokenDoLogin($this->postJson('/api/auth/login', ['email' => $operador->email, 'password' => 'password']));
        $this->app['auth']->forgetGuards();

        $this->withHeader('Cookie', "estoque_ti_jwt={$token}")
            ->postJson('/api/auth/login', ['email' => $outro->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.id', $outro->id);
    }

    public function test_desativacao_vale_para_qualquer_formato_de_falso(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->gestor()->create();
        $token = $this->tokenDoLogin($this->postJson('/api/auth/login', ['email' => $alvo->email, 'password' => 'password']));
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'jwt');
        User::bindDbSession($admin); // os testes reutilizam a mesma conexão do login acima

        $this->putJson("/api/usuarios/{$admin->id}", ['ativo' => 0])->assertStatus(422);
        $this->assertTrue($admin->fresh()->ativo);

        // Desativar encerra as sessões: reativar depois não pode ressuscitá-las.
        $this->putJson("/api/usuarios/{$alvo->id}", ['ativo' => 0])->assertOk();
        $this->putJson("/api/usuarios/{$alvo->id}", ['ativo' => 1])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Cookie', "estoque_ti_jwt={$token}")->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_numeros_maiores_que_a_coluna_sao_recusados(): void
    {
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $item = $this->item();

        $this->putJson("/api/catalogo/{$item->id}", ['quantidade_minima' => 5_000_000_000])
            ->assertStatus(422)->assertJsonValidationErrors('quantidade_minima');
        $this->postJson('/api/estoque/entrada', ['item_id' => $item->id, 'quantidade' => 1, 'valor_unitario' => 1e12])
            ->assertStatus(422)->assertJsonValidationErrors('valor_unitario');
    }

    public function test_listagens_tem_ordem_unica_entre_paginas(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name' => 'Igual']), 'jwt');
        foreach (range(1, 30) as $i) {
            $this->item(['nome' => 'Igual', 'descricao' => str_repeat((string) $i, 50)]);
            User::factory()->gestor()->create(['name' => 'Igual']);
        }

        foreach (['catalogo', 'estoque', 'estoque?sort=saldo', 'estoque?sort=status', 'usuarios'] as $rota) {
            $sql = [];
            DB::listen(function ($q) use (&$sql) {
                $sql[] = $q->sql;
            });
            $ids = [];
            foreach (range(1, 7) as $pagina) {
                $url = "/api/{$rota}".(str_contains($rota, '?') ? '&' : '?')."per_page=5&page={$pagina}";
                $ids = array_merge($ids, array_column($this->getJson($url)->assertOk()->json('data'), 'id'));
            }
            $this->assertSame(count($ids), count(array_unique($ids)), "{$rota}: registros repetidos entre páginas");
            $ordenadas = array_filter($sql, fn ($s) => str_contains($s, 'order by') && str_contains($s, 'limit'));
            $this->assertNotEmpty($ordenadas);
            foreach ($ordenadas as $s) {
                $this->assertMatchesRegularExpression('/[`"]id[`"] asc limit/', $s, "{$rota}: falta o desempate por id");
            }
        }
    }

    public function test_ponto_de_pedido_nao_infla_por_arredondamento(): void
    {
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $item = $this->item(['lead_time_dias' => 30]);
        $ledger = app(LedgerService::class);
        $ledger->entrada($item, 25);
        $ledger->saida($item, 20, 'consumo', ['clinica_id' => Clinica::where('sede', true)->value('id')]);

        // 20 em 30 dias com 30 dias de reposição = 20 unidades.
        $this->getJson('/api/relatorios/criticos')->assertOk()->assertJsonPath('data.0.ponto_pedido', 20);
    }

    public function test_reservas_com_status_vazio_lista_as_pendentes(): void
    {
        $item = $this->item();
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        app(LedgerService::class)->entrada($item, 5);
        app(LedgerService::class)->reservar($item, 1, 'Ana');

        $this->getJson('/api/reservas?status=')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_webhook_recusa_item_inativo_e_aceita_cliente_com_nome_longo(): void
    {
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $item = $this->item();
        $inativo = $this->item(['nome' => 'Antigo']);
        $inativo->delete();
        app(LedgerService::class)->entrada($item, 5);

        $this->postJson('/api/webhooks/auvo', ['taskID' => 1, 'item_id' => $inativo->id])
            ->assertStatus(422)->assertJsonValidationErrors('item_id');

        $this->postJson('/api/webhooks/auvo', ['taskID' => 123, 'item_id' => $item->id, 'customerDescription' => str_repeat('é', 150)])
            ->assertCreated();
        $solicitante = Reserva::firstOrFail()->solicitante;
        $this->assertSame(150, mb_strlen($solicitante));
        $this->assertStringEndsWith('(Tarefa Auvo #123)', $solicitante);
    }

    private function auvoConfigurado(): void
    {
        config(['services.auvo.key' => 'chave', 'services.auvo.token' => 'token', 'services.auvo.url' => 'https://auvo.test/v2']);
        Cache::forget('auvo_access_token');
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
    }

    public function test_auvo_aceita_resposta_sem_campos_opcionais(): void
    {
        $this->auvoConfigurado();
        Http::fake([
            '*/login/*' => Http::response(['result' => ['accessToken' => 'abc']]),
            '*/tickets/5' => Http::response(['result' => ['id' => 5, 'customerName' => 'Loja 1']]),
            '*/tickets/6' => Http::response([], 404),
            '*/tasks/6' => Http::response(['result' => ['taskID' => 6, 'userToName' => 'Ana']]),
        ]);

        $this->getJson('/api/auvo/tarefas/5')->assertOk()->assertJsonPath('data.solicitante', 'Loja 1 (Chamado Auvo #5)');
        $this->getJson('/api/auvo/tarefas/6')->assertOk()->assertJsonPath('data.solicitante', 'Ana (Tarefa Auvo #6)');
    }

    public function test_auvo_fora_do_ar_nao_responde_como_erro_de_validacao(): void
    {
        $this->auvoConfigurado();
        Http::fake(fn () => throw new ConnectionException('sem rota'));
        $this->getJson('/api/auvo/tarefas/5')->assertStatus(503)
            ->assertJsonPath('message', 'Serviço de integração externa indisponível no momento.');
    }

    public function test_auvo_que_recusa_as_credenciais_responde_502(): void
    {
        $this->auvoConfigurado();
        Http::fake(['*/login/*' => Http::response([], 401)]);
        $this->getJson('/api/auvo/tarefas/5')->assertStatus(502)
            ->assertJsonPath('message', 'Falha ao autenticar no serviço externo.');
    }

    public function test_auvo_renova_o_token_recusado(): void
    {
        $this->auvoConfigurado();
        Cache::put('auvo_access_token', 'vencido', 600);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/login/')) {
                return Http::response(['result' => ['accessToken' => 'novo']]);
            }

            return $request->hasHeader('Authorization', 'Bearer novo')
                ? Http::response(['result' => ['id' => 5, 'customerName' => 'Loja 1']])
                : Http::response([], 401);
        });

        $this->getJson('/api/auvo/tarefas/5')->assertOk()->assertJsonPath('data.task_id', 5);
    }

    public function test_numero_de_tarefa_enorme_nao_gera_erro_interno(): void
    {
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');

        $this->getJson('/api/auvo/tarefas/99999999999999999999')->assertNotFound();
        $this->getJson('/api/catalogo/99999999999999999999')->assertMethodNotAllowed(); // o caminho só existe para PUT/DELETE
    }

    public function test_pagina_raiz_nao_depende_da_tabela_de_sessoes(): void
    {
        config(['session.driver' => 'database']); // o sistema usa JWT: a tabela `sessions` não existe

        $this->get('/')->assertOk();
    }

    public function test_acesso_sem_login_responde_401_mesmo_sem_pedir_json(): void
    {
        $this->get('/api/auth/me')->assertUnauthorized()->assertJsonStructure(['message']);
    }

    public function test_cargo_operador_antigo_nao_existe_mais(): void
    {
        $this->actingAs(User::factory()->admin()->create(), 'jwt');
        $novo = ['name' => 'Novo Técnico', 'email' => 'novo.tecnico@estoque.local', 'password' => 'SenhaForte123'];

        $this->postJson('/api/usuarios', $novo + ['role' => 'operador'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->postJson('/api/usuarios', $novo + ['role' => 'gestor'])
            ->assertCreated()->assertJsonPath('data.role_label', 'Operador de TI');
    }

    public function test_erro_de_senha_aparece_na_resposta_de_validacao(): void
    {
        $this->actingAs(User::factory()->admin()->create(), 'jwt');

        $this->postJson('/api/usuarios', ['name' => 'Novo Técnico', 'email' => 'novo.tecnico@estoque.local', 'password' => 'curta', 'role' => 'gestor'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_admin_que_troca_a_propria_senha_na_equipe_encerra_as_outras_sessoes(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'password']);
        $entrar = function () use ($admin) {
            $this->app['auth']->forgetGuards();

            return $this->tokenDoLogin($this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password']));
        };
        $situacao = function (string $token) {
            $this->app['auth']->forgetGuards();

            return $this->getJson('/api/auth/me', ['Authorization' => "Bearer $token"])->status();
        };
        [$outra, $atual] = [$entrar(), $entrar()];
        $this->assertSame(200, $situacao($outra));

        $this->app['auth']->forgetGuards();
        $resposta = $this->putJson("/api/usuarios/{$admin->id}", ['password' => 'nova-senha-1'], ['Authorization' => "Bearer $atual"])->assertOk();

        $this->assertSame(401, $situacao($outra));
        $novo = $resposta->getCookie(JwtService::COOKIE_NAME, false)?->getValue();
        $this->assertNotNull($novo);
        $this->assertSame(200, $situacao(Crypt::decryptString($novo)));
    }

    public function test_mensagens_da_api_saem_em_portugues(): void
    {
        $this->getJson('/api/estoque')->assertUnauthorized()
            ->assertJsonPath('message', 'Sessão encerrada ou inexistente. Entre novamente.');

        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $this->postJson('/api/catalogo', [])->assertStatus(422)
            ->assertJsonPath('message', 'O campo nome é obrigatório. (e mais 2 erros)')
            ->assertJsonPath('errors.quantidade_minima.0', 'O campo quantidade mínima é obrigatório.');
        $this->postJson('/api/estoque/saida', ['item_id' => $this->item()->id, 'quantidade' => 1, 'motivo' => 'dano', 'clinica_id' => null])
            ->assertJsonPath('errors.justificativa.0', 'Informe o que aconteceu com o item na baixa por dano.');
        $this->getJson('/api/catalogo/999')->assertNotFound()->assertJsonPath('message', 'Registro não encontrado.');
        $this->getJson('/api/nao-existe')->assertNotFound()->assertJsonPath('message', 'Rota não encontrada.');
        $this->getJson('/api/categorias/1')->assertStatus(405)->assertJsonPath('message', 'Método não permitido nesta rota.');
    }
}
