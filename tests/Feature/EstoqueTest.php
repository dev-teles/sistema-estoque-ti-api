<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Clinica;
use App\Models\Item;
use App\Models\LogAcesso;
use App\Models\Movimentacao;
use App\Models\Reserva;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\TestCase;

class EstoqueTest extends TestCase
{
    use RefreshDatabase;

    private Categoria $categoria;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->categoria = Categoria::create(['nome' => 'Periféricos']);
        $this->item = Item::create([
            'categoria_id' => $this->categoria->id,
            'nome' => 'Mouse USB',
            'quantidade_minima' => 5,
            'lead_time_dias' => 7,
        ]);
    }

    private function gestor(): User
    {
        return User::factory()->gestor()->create();
    }

    private function sedeId(): int
    {
        return Clinica::where('sede', true)->value('id');
    }

    public function test_login_devolve_token_e_me_retorna_usuario(): void
    {
        $user = $this->gestor();

        $resp = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertCookie('estoque_ti_jwt')
            ->assertJsonStructure(['expires_in', 'user' => ['id', 'role', 'role_label']])
            ->assertJsonMissingPath('token'); // o site usa só o cookie HttpOnly

        $token = $this->tokenDoLogin($resp);
        $this->assertSame(2, substr_count($token, '.'));

        // Autenticação via cookie HttpOnly server-side
        $this->withHeader('Cookie', "estoque_ti_jwt={$token}")->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('data.role', 'gestor')->assertJsonPath('data.role_label', 'Operador de TI');

        $this->withHeader('Cookie', "estoque_ti_jwt={$token}")->postJson('/api/auth/logout')
            ->assertOk()->assertCookieExpired('estoque_ti_jwt');
        $this->app['auth']->forgetGuards();
        $this->withHeader('Cookie', "estoque_ti_jwt={$token}")->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_login_invalido_e_registado(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'x@x.com', 'password' => 'errada'])->assertStatus(422);
        $this->assertDatabaseHas('logs_acesso', ['evento' => 'login_falhou', 'email' => 'x@x.com']);
    }

    public function test_entrada_e_saida_atualizam_saldo_e_livro_razao(): void
    {
        $this->actingAs($this->gestor(), 'jwt');

        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10])
            ->assertCreated()->assertJsonPath('data.saldo_fisico_apos', 10);

        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 3, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])
            ->assertCreated()->assertJsonPath('data.delta_fisico', -3)->assertJsonPath('data.saldo_fisico_apos', 7);

        $this->getJson('/api/estoque')->assertOk()
            ->assertJsonPath('data.0.saldo_fisico', 7)
            ->assertJsonPath('data.0.status_reposicao', 'regular')
            ->assertJsonPath('meta.total', 1);

        $this->assertSame(2, Movimentacao::count());
    }

    public function test_saida_maior_que_saldo_e_rejeitada(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 2]);

        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 3, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])
            ->assertStatus(422);

        $this->assertSame(2, $this->item->estoque()->first()->saldo_fisico);
    }

    public function test_fluxo_de_reserva_confirmar_e_cancelar(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);

        $r1 = $this->postJson('/api/reservas', ['item_id' => $this->item->id, 'quantidade' => 4, 'solicitante' => 'Ana', 'clinica_id' => $this->sedeId()])
            ->assertCreated()->json('data.id');
        $r2 = $this->postJson('/api/reservas', ['item_id' => $this->item->id, 'quantidade' => 6, 'solicitante' => 'Bruno', 'clinica_id' => $this->sedeId()])
            ->assertCreated()->json('data.id');

        // Disponível = 0: não é possível reservar mais nem dar saída.
        $this->postJson('/api/reservas', ['item_id' => $this->item->id, 'quantidade' => 1, 'solicitante' => 'Caio', 'clinica_id' => $this->sedeId()])->assertStatus(422);
        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])->assertStatus(422);

        $this->postJson("/api/reservas/{$r1}/confirmar")->assertOk()->assertJsonPath('data.status', 'entregue');
        $this->postJson("/api/reservas/{$r2}/cancelar")->assertOk()->assertJsonPath('data.status', 'cancelado');
        $this->postJson("/api/reservas/{$r2}/confirmar")->assertStatus(422);

        $estoque = $this->item->estoque()->first();
        $this->assertSame(6, $estoque->saldo_fisico);
        $this->assertSame(0, $estoque->saldo_reservado);
    }

    public function test_estorno_reverte_uma_unica_vez(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $mov = $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10])->json('data.id');

        $payload = ['movimentacao_id' => $mov, 'justificativa' => 'Lançamento em duplicado na NF'];
        $this->postJson('/api/estoque/estorno', $payload)->assertCreated()->assertJsonPath('data.delta_fisico', -10);
        $this->postJson('/api/estoque/estorno', $payload)->assertStatus(422);

        $this->assertSame(0, $this->item->estoque()->first()->saldo_fisico);
    }

    public function test_operador_de_ti_cria_item_no_catalogo(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/catalogo', ['nome' => 'Teclado ABNT2', 'numero_serie' => '2136', 'categoria_id' => $this->categoria->id, 'quantidade_minima' => 1, 'lead_time' => 3])
            ->assertCreated()
            ->assertJsonPath('data.numero_serie', '2136')
            ->assertJsonPath('data.lead_time_dias', 3)
            ->assertJsonPath('data.saldo_fisico', 0);

        $this->postJson('/api/catalogo', ['nome' => 'Inválido', 'numero_serie' => '12345', 'categoria_id' => $this->categoria->id, 'quantidade_minima' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['numero_serie']);

        $this->getJson('/api/estoque?search=2136')->assertOk()->assertJsonPath('data.0.item.numero_serie', '2136');
    }

    public function test_auditoria_bloqueia_saidas_e_gera_ajustes(): void
    {
        $gestor = $this->gestor();
        $operador = $this->gestor();
        $this->actingAs($gestor, 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);

        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])
            ->assertCreated()->json('data.id');

        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])
            ->assertStatus(423)
            ->assertJsonPath('message', 'Esta categoria está em auditoria: saídas, retiradas e estornos ficam bloqueados até a auditoria ser finalizada.');

        // Contagem cega: o detalhe não expõe o saldo do sistema.
        $this->actingAs($operador, 'jwt');
        $this->getJson("/api/auditorias/{$auditoria}")->assertOk()->assertJsonMissingPath('data.itens.0.saldo_sistema');
        $this->postJson("/api/auditorias/{$auditoria}/contagem", [
            'contagens' => [['item_id' => $this->item->id, 'quantidade_contada' => 8]],
        ])->assertOk();

        $this->actingAs($gestor, 'jwt');
        $this->getJson("/api/auditorias/{$auditoria}/reconciliacao")->assertJsonPath('data.itens.0.diferenca', -2);
        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk()->assertJsonPath('ajustes.0.diferenca', -2);

        $this->assertSame(8, $this->item->estoque()->first()->saldo_fisico);
        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])
            ->assertCreated();
    }

    private function contar(int $auditoria, int $quantidade): void
    {
        $this->postJson("/api/auditorias/{$auditoria}/contagem", [
            'contagens' => [['item_id' => $this->item->id, 'quantidade_contada' => $quantidade]],
        ])->assertOk();
    }

    public function test_auditoria_preserva_entradas_registadas_depois_da_contagem(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $entrada = fn (int $q) => $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => $q])->assertCreated();
        $entrada(10);
        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->json('data.id');

        $this->contar($auditoria, 8); // faltam 2
        $entrada(5);

        $this->getJson("/api/auditorias/{$auditoria}/reconciliacao")
            ->assertJsonPath('data.itens.0.saldo_sistema', 10)
            ->assertJsonPath('data.itens.0.diferenca', -2);
        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk()->assertJsonPath('ajustes.0.diferenca', -2);

        $this->assertSame(13, $this->item->estoque()->first()->saldo_fisico);
        $this->getJson("/api/auditorias/{$auditoria}")
            ->assertJsonPath('data.itens.0.saldo_sistema', 10)
            ->assertJsonPath('data.itens.0.diferenca', -2);
    }

    public function test_recontagem_usa_o_saldo_do_momento_da_nova_contagem(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);
        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->json('data.id');

        $this->contar($auditoria, 10);
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 5]);
        $this->contar($auditoria, 15);

        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk()->assertJsonPath('ajustes', []);
        $this->assertSame(15, $this->item->estoque()->first()->saldo_fisico);
    }

    public function test_categoria_aceita_uma_auditoria_aberta_por_vez(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $outra = Categoria::create(['nome' => 'Cabos']);

        $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->assertCreated();
        $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])
            ->assertStatus(422)->assertJsonPath('message', 'Já existe uma auditoria em andamento para esta categoria.');
        $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $outra->id])->assertCreated();

        $this->assertSame(1, Auditoria::where('categoria_id', $this->categoria->id)->count());
    }

    public function test_resultado_da_auditoria_finalizada_nao_muda_com_o_catalogo(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);
        $inativoAntes = Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Mouse antigo', 'quantidade_minima' => 1]);
        $inativoAntes->delete();
        $naoContado = Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Mousepad', 'quantidade_minima' => 1]);
        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->json('data.id');
        $this->contar($auditoria, 9);
        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk();

        // Depois de finalizada: item novo na categoria e o item contado mudando de categoria.
        $this->travel(1)->minutes();
        Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Mouse novo', 'quantidade_minima' => 1]);
        $outra = Categoria::create(['nome' => 'Cabos']);
        $this->putJson("/api/catalogo/{$this->item->id}", ['categoria_id' => $outra->id])->assertOk();

        $itens = $this->getJson("/api/auditorias/{$auditoria}")->assertOk()->json('data.itens');

        $this->assertSame([$this->item->id, $naoContado->id], array_column($itens, 'item_id'));
        $this->assertSame([9, null], array_column($itens, 'quantidade_contada'));
        $this->assertSame(-1, $itens[0]['diferenca']);
    }

    public function test_categoria_em_auditoria_nao_ganha_item_novo_nem_restaurado(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $antigo = Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Mouse antigo', 'quantidade_minima' => 1]);
        $antigo->delete();
        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->json('data.id');
        $novo = ['categoria_id' => $this->categoria->id, 'nome' => 'Mouse vertical', 'quantidade_minima' => 1];

        // Entrar na categoria mudaria a contagem já começada.
        $this->postJson('/api/catalogo', $novo)->assertStatus(423);
        $this->postJson("/api/catalogo/{$antigo->id}/restaurar")->assertStatus(423);
        $this->assertNotNull($antigo->fresh()->deleted_at);

        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk();
        $this->postJson('/api/catalogo', $novo)->assertCreated();
        $this->postJson("/api/catalogo/{$antigo->id}/restaurar")->assertOk();
    }

    public function test_item_em_auditoria_nao_muda_de_categoria_nem_e_inativado(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);
        $outra = Categoria::create(['nome' => 'Cabos']);
        $teclado = Item::create(['categoria_id' => $outra->id, 'nome' => 'Teclado', 'quantidade_minima' => 1]);
        $auditoria = $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->categoria->id])->json('data.id');
        $mensagem = 'Categoria em auditoria: nenhum item pode entrar, sair ou ser inativado nela até a auditoria ser finalizada.';

        // Sair da categoria auditada liberaria as saídas; entrar nela mudaria a contagem já começada.
        $this->putJson("/api/catalogo/{$this->item->id}", ['categoria_id' => $outra->id])
            ->assertStatus(423)->assertJsonPath('message', $mensagem);
        $this->putJson("/api/catalogo/{$teclado->id}", ['categoria_id' => $this->categoria->id])
            ->assertStatus(423)->assertJsonPath('message', $mensagem);
        // Inativado, o item sumiria da contagem e da conferência, mas o ajuste sairia ao finalizar.
        $this->deleteJson("/api/catalogo/{$this->item->id}")
            ->assertStatus(423)->assertJsonPath('message', $mensagem);

        $this->putJson("/api/catalogo/{$this->item->id}", ['nome' => 'Mouse USB sem fio', 'categoria_id' => $this->categoria->id])
            ->assertOk();
        $this->assertSame($this->categoria->id, $this->item->fresh()->categoria_id);
        $this->assertNull($this->item->fresh()->deleted_at);

        $this->postJson("/api/auditorias/{$auditoria}/finalizar")->assertOk();
        $this->putJson("/api/catalogo/{$this->item->id}", ['categoria_id' => $outra->id])->assertOk();
        $this->deleteJson("/api/catalogo/{$this->item->id}")->assertOk();
    }

    public function test_relatorios_usam_o_fuso_horario_local(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->travelTo(Carbon::parse('2026-11-30 22:30', 'America/Sao_Paulo')->utc());
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 7])->assertCreated();

        $this->getJson('/api/relatorios/mensal')->assertJsonPath('data.mes', '2026-11')
            ->assertJsonPath('data.periodo.inicio', '2026-11-01')->assertJsonPath('data.periodo.fim', '2026-11-30')
            ->assertJsonPath('data.totais.entradas', 7);
        $this->getJson('/api/relatorios/mensal?mes=2026-12')->assertJsonPath('data.totais.entradas', 0)
            ->assertJsonPath('data.totais.saldo_inicial', 7);
        $this->getJson('/api/movimentacoes?data_inicio=2026-11-30&data_fim=2026-11-30')->assertJsonCount(1, 'data');
        $this->getJson('/api/movimentacoes?data_inicio=2026-12-01')->assertJsonCount(0, 'data');
    }

    public function test_lista_de_compras_ignora_item_sem_minimo_e_sem_consumo(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $semMinimo = Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Adaptador sob demanda', 'quantidade_minima' => 0, 'lead_time_dias' => 0]);

        $lista = collect($this->getJson('/api/relatorios/criticos')->assertOk()->json('data'));

        $this->assertNull($lista->firstWhere('item_id', $semMinimo->id));
        $this->assertTrue($lista->every(fn ($linha) => $linha['sugestao_compra'] > 0));
    }

    public function test_lista_de_compras_ignora_saidas_estornadas(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->item->update(['lead_time_dias' => 60]);
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 400]);
        $saida = $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 300, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()])->json('data.id');
        $this->getJson('/api/relatorios/criticos')->assertJsonPath('data.0.consumo_medio_diario', 10);

        $this->postJson('/api/estoque/estorno', ['movimentacao_id' => $saida, 'justificativa' => 'lançada por engano'])->assertCreated();

        $this->getJson('/api/relatorios/criticos')->assertJsonCount(0, 'data');
    }

    public function test_sanitizacao_preserva_textos_legitimos(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $salvar = fn (string $nome) => $this->postJson('/api/catalogo', ['nome' => $nome, 'categoria_id' => $this->categoria->id, 'quantidade_minima' => 1])->assertCreated()->json('data.nome');

        foreach (['Fonte <500W 80 Plus', 'Cabo > 2m e < 5m', 'Garantia até a data: 10/12/2027'] as $texto) {
            $this->assertSame($texto, $salvar($texto));
        }

        foreach (['<b>Mouse</b>', 'Mouse <img src=x', 'Mouse <<script>x</script>', 'Mouse data:text/html,oi', 'Mouse <!-- x -->'] as $texto) {
            $salvo = $salvar($texto);
            $this->assertStringContainsString('Mouse', $salvo);
            $this->assertDoesNotMatchRegularExpression('#<[a-z/!]|data:#i', $salvo);
        }
    }

    public function test_catalogo_lista_apenas_inativos_para_restauracao(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $outro = Item::create(['categoria_id' => $this->categoria->id, 'nome' => 'Webcam', 'quantidade_minima' => 1]);
        $this->deleteJson("/api/catalogo/{$outro->id}")->assertOk();

        $this->getJson('/api/catalogo?apenas_inativos=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $outro->id);
        $this->postJson("/api/catalogo/{$outro->id}/restaurar")->assertOk();
        $this->getJson('/api/catalogo?apenas_inativos=1')->assertJsonCount(0, 'data');
    }

    public function test_movimentacoes_sao_imutaveis(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $id = $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 5])->json('data.id');
        $mov = Movimentacao::findOrFail($id);

        $this->expectException(LogicException::class);
        $mov->quantidade = 999;
        $mov->save();
    }

    public function test_relatorios_mensal_e_criticos(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10]);
        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 6, 'motivo' => 'consumo', 'clinica_id' => $this->sedeId()]);
        $this->postJson('/api/estoque/saida', ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'dano', 'justificativa' => 'Caiu']);

        $this->getJson('/api/relatorios/mensal')->assertOk()
            ->assertJsonPath('data.totais.entradas', 10)
            ->assertJsonPath('data.totais.consumo', 6)
            ->assertJsonPath('data.totais.baixas_dano', 1)
            ->assertJsonPath('data.totais.saldo_final', 3);

        // Disponível 3 <= mínimo 5 (+ consumo × lead time) → crítico para reposição.
        $this->getJson('/api/relatorios/criticos')->assertOk()->assertJsonPath('data.0.item_id', $this->item->id);

        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.kpis.itens_alerta', 1);
    }

    public function test_rls_isola_linhas_e_bloqueia_escrita_indevida(): void
    {
        $operador = $this->gestor();
        $gestor = $this->gestor();

        LogAcesso::registrar('login', $operador);
        LogAcesso::registrar('login', $gestor);

        $this->actingAs($operador, 'jwt');

        // Global Scope RLS: operador só enxerga os próprios logs de acesso
        $this->assertSame(1, LogAcesso::count());

        // Write Guard RLS: operador não pode alterar outro usuário nem criar item diretamente no Model
        $this->expectException(AuthorizationException::class);
        $gestor->update(['name' => 'Hack']);
    }

    public function test_dados_sensiveis_e_payload_jwt_sao_criptografados_em_repouso(): void
    {
        $gestor = $this->gestor();
        $this->actingAs($gestor, 'jwt');

        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 5]);
        $this->postJson('/api/estoque/saida', [
            'item_id' => $this->item->id,
            'quantidade' => 1,
            'motivo' => 'dano',
            'destino' => 'Bancada Secreta TI',
            'justificativa' => 'Placa queimada por surto elétrico',
        ])->assertCreated();

        $rawMov = DB::table('movimentacoes')->where('tipo', 'saida')->first();
        $this->assertStringNotContainsString('Bancada Secreta TI', (string) $rawMov->destino);
        $this->assertStringNotContainsString('Placa queimada', (string) $rawMov->justificativa);
        $movModel = Movimentacao::findOrFail($rawMov->id);
        $this->assertSame('Bancada Secreta TI', $movModel->destino);
        $this->assertSame('Placa queimada por surto elétrico', $movModel->justificativa);

        // Verifica que o payload do JWT não expõe sub, role ou jti em texto aberto
        $token = $this->tokenDoLogin($this->postJson('/api/auth/login', ['email' => $gestor->email, 'password' => 'password'])
            ->assertOk());
        [, $payloadB64] = explode('.', $token);
        $payload = json_decode((string) base64_decode(strtr($payloadB64, '-_', '+/')), true);
        $this->assertArrayHasKey('enc', $payload);
        $this->assertArrayNotHasKey('sub', $payload);
        $this->assertArrayNotHasKey('role', $payload);
        $this->assertArrayNotHasKey('jti', $payload);
    }

    public function test_mass_assignment_e_bloqueado_para_campos_protegidos(): void
    {
        $operador = $this->gestor();
        $this->actingAs($operador, 'jwt');

        // 1. User: role e ativo estão fora de $fillable
        try {
            $operador->update(['role' => 'admin', 'ativo' => false]);
            $this->fail('Esperava MassAssignmentException ao tentar alterar role/ativo em User.');
        } catch (MassAssignmentException) {
            $this->addToAssertionCount(1);
        }

        // 2. Estoque: bloqueado contra mass assignment ($guarded = ['*'])
        $estoque = $this->item->estoque()->firstOrFail();
        try {
            $estoque->update(['saldo_fisico' => 999]);
            $this->fail('Esperava MassAssignmentException ao tentar alterar saldo_fisico em Estoque.');
        } catch (MassAssignmentException) {
            $this->addToAssertionCount(1);
        }

        // 3. Movimentacao: bloqueada contra mass assignment ($guarded = ['*'])
        try {
            Movimentacao::create([
                'item_id' => $this->item->id,
                'user_id' => $operador->id,
                'tipo' => Movimentacao::TIPO_ENTRADA,
                'quantidade' => 10,
                'delta_fisico' => 10,
                'delta_reservado' => 0,
                'saldo_fisico_apos' => 10,
                'saldo_reservado_apos' => 0,
            ]);
            $this->fail('Esperava MassAssignmentException ao tentar criar Movimentacao via mass assignment.');
        } catch (MassAssignmentException) {
            $this->addToAssertionCount(1);
        }

        // 4. API: enviar campos de sistema extras em POST /api/reservas não sobrescreve status nem user_id
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 5])->assertCreated();
        $reservaId = $this->postJson('/api/reservas', [
            'item_id' => $this->item->id,
            'quantidade' => 1,
            'solicitante' => 'Ana',
            'clinica_id' => $this->sedeId(),
            'status' => 'entregue',
            'user_id' => 999,
        ])->assertCreated()->json('data.id');

        $reserva = Reserva::findOrFail($reservaId);
        $this->assertSame(Reserva::STATUS_RESERVADO, $reserva->status);
        $this->assertSame($operador->id, $reserva->user_id);
    }

    public function test_cookie_protegido_e_senha_com_hash_bcrypt(): void
    {
        $admin = User::factory()->admin()->create();

        $resp = $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertOk();

        $cookie = collect($resp->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'estoque_ti_jwt');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNull($resp->json('token'));
        $this->assertNotSame($this->tokenDoLogin($resp), $cookie->getValue()); // o cookie guarda o token cifrado

        // Autentica com o valor cifrado do cookie e cria um novo usuário
        $novoId = $this->withHeader('Cookie', 'estoque_ti_jwt='.urlencode((string) $cookie->getValue()))
            ->postJson('/api/usuarios', [
                'name' => 'Novo Técnico TI',
                'email' => 'tecnico.novo@estoque.local',
                'password' => 'SenhaForte123',
                'role' => 'gestor',
            ])->assertCreated()->json('data.id');

        $rawHash = (string) DB::table('users')->where('id', $novoId)->value('password');
        $this->assertNotSame('SenhaForte123', $rawHash);
        $this->assertStringStartsWith('$2y$', $rawHash);
        $this->assertTrue(Hash::check('SenhaForte123', $rawHash));
    }

    public function test_rate_limit_e_bot_protection_bloqueiam_abuso(): void
    {
        // 1. BotProtection: Honeypot preenchido é bloqueado com 422
        $this->postJson('/api/auth/login', [
            'email' => 'admin@estoque.local',
            'password' => 'password',
            'website' => 'http://spam-bot.invalid',
        ])->assertStatus(422);

        // 2. BotProtection: User-Agent de scanner malicioso é bloqueado com 403
        $this->withHeader('User-Agent', 'sqlmap/1.7')->getJson('/api/auth/me')
            ->assertForbidden();
        $this->flushHeaders();

        // 3. Rate Limit: após 5 tentativas de login no mesmo minuto para o mesmo e-mail, a 6ª retorna 429
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => 'alvo.bruteforce@estoque.local',
                'password' => 'errada',
            ])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', [
            'email' => 'alvo.bruteforce@estoque.local',
            'password' => 'errada',
        ])->assertStatus(429);
    }

    public function test_queries_parametrizadas_e_sanitizacao_xss_bloqueiam_injecao(): void
    {
        $gestor = $this->gestor();
        $this->actingAs($gestor, 'jwt');

        // 1. Tentativa de XSS no cadastro de item: tags <script>, event handlers e javascript: são removidos
        $resp = $this->postJson('/api/catalogo', [
            'nome' => 'Monitor 24 <script>alert("xss")</script> onload=alert(1)',
            'descricao' => '<img src=x onerror=alert(1)>javascript:evil() Full HD',
            'categoria_id' => $this->categoria->id,
            'quantidade_minima' => 2,
        ])->assertCreated();

        $resp->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');

        $nomeSalvo = (string) $resp->json('data.nome');
        $descSalva = (string) $resp->json('data.descricao');
        $this->assertStringNotContainsString('<script>', $nomeSalvo);
        $this->assertStringNotContainsString('onload=', $nomeSalvo);
        $this->assertStringNotContainsString('<img', $descSalva);
        $this->assertStringNotContainsString('onerror=', $descSalva);
        $this->assertStringNotContainsString('javascript:', $descSalva);
        $this->assertStringContainsString('Monitor 24', $nomeSalvo);

        // 2. Tentativa de SQL Injection e Wildcard Injection (%) em busca parametrizada LIKE
        $this->getJson('/api/catalogo?search='.urlencode("' OR 1=1 --"))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Buscar literal "%" não deve retornar todos os itens (curinga escapado via addcslashes)
        $this->getJson('/api/catalogo?search='.urlencode('%'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_validacao_de_input_e_bloqueio_de_uploads_indevidos(): void
    {
        $gestor = $this->gestor();
        $this->actingAs($gestor, 'jwt');

        // 1. Tentativa de upload de arquivo executável/script em rota da API é bloqueada com 422
        $arquivoMalicioso = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
        $this->post('/api/catalogo', [
            'nome' => 'Item com anexo indevido',
            'categoria_id' => $this->categoria->id,
            'quantidade_minima' => 1,
            'arquivo' => $arquivoMalicioso,
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('message', 'Upload de arquivos não é permitido nesta rota.');
    }

    public function test_trim_nas_respostas_security_headers_e_force_https(): void
    {
        $gestor = $this->gestor();
        $this->actingAs($gestor, 'jwt');

        // 1. Trim nas respostas de API: remove links/path internos da paginação e metadados como updated_at/deleted_at
        $resp = $this->getJson('/api/catalogo')->assertOk();
        $resp->assertJsonMissingPath('links')
            ->assertJsonMissingPath('meta.links')
            ->assertJsonMissingPath('meta.path')
            ->assertJsonMissingPath('data.0.updated_at')
            ->assertJsonMissingPath('data.0.deleted_at');

        // 2. Security Headers completos na resposta
        $resp->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-XSS-Protection', '0')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('Permissions-Policy');

        // 3. Force HTTPS: quando FORCE_HTTPS=true, requisições HTTP sem TLS são bloqueadas com 403.
        // Lido da config, e não do env(), para continuar valendo com a configuração em cache.
        config(['estoque.force_https' => true]);
        $this->getJson('http://localhost/api/catalogo')->assertForbidden();
        $this->withHeader('X-Forwarded-Proto', 'https')->getJson('http://localhost/api/catalogo')->assertOk();
    }
}
