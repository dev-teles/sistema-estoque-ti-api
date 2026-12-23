<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Clinica;
use App\Models\Item;
use App\Models\Movimentacao;
use App\Models\Reserva;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Retirada aguardando retirada pode ser editada; depois de entregue ou cancelada, não. */
class ReservaEdicaoTest extends TestCase
{
    use RefreshDatabase;

    private Item $mouse;

    private Item $teclado;

    private int $sede;

    private int $norte;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $categoria = Categoria::create(['nome' => 'Periféricos']);
        $this->mouse = Item::create(['categoria_id' => $categoria->id, 'nome' => 'Mouse USB', 'quantidade_minima' => 0]);
        $this->teclado = Item::create(['categoria_id' => $categoria->id, 'nome' => 'Teclado ABNT2', 'quantidade_minima' => 0]);
        app(LedgerService::class)->entrada($this->mouse, 10);
        app(LedgerService::class)->entrada($this->teclado, 10);

        $this->sede = Clinica::where('sede', true)->value('id');
        $this->norte = Clinica::create(['nome' => 'SupraMed Zona Norte'])->id;
    }

    private function reservar(int $quantidade = 2): int
    {
        return $this->postJson('/api/reservas', [
            'item_id' => $this->mouse->id, 'quantidade' => $quantidade, 'clinica_id' => $this->sede,
            'solicitante' => 'Setor: RH', 'observacao' => 'Retirada na sala do TI',
        ])->assertCreated()->json('data.id');
    }

    /** Envia a reserva inteira, com as mudanças por cima dos dados originais. */
    private function editar(int $id, array $mudancas): TestResponse
    {
        return $this->putJson("/api/reservas/$id", $mudancas + [
            'item_id' => $this->mouse->id, 'quantidade' => 2, 'clinica_id' => $this->sede,
            'solicitante' => 'Setor: RH', 'observacao' => 'Retirada na sala do TI',
        ]);
    }

    private function reservado(Item $item): int
    {
        return $item->estoque()->first()->saldo_reservado;
    }

    public function test_edita_clinica_vinculo_e_forma_de_retirada(): void
    {
        $id = $this->reservar();

        $this->editar($id, ['clinica_id' => $this->norte, 'solicitante' => 'Supervisora: Ana', 'observacao' => 'Entrega na clínica'])
            ->assertOk()
            ->assertJsonPath('data.clinica.nome', 'SupraMed Zona Norte')
            ->assertJsonPath('data.solicitante', 'Supervisora: Ana')
            ->assertJsonPath('data.observacao', 'Entrega na clínica');

        $this->assertSame(2, $this->reservado($this->mouse));
        $this->assertSame(1, Movimentacao::where('reserva_id', $id)->count(), 'Sem mudar item nem quantidade, o histórico não muda.');
    }

    public function test_aumentar_e_diminuir_a_quantidade_ajusta_o_reservado(): void
    {
        $id = $this->reservar(2);

        $this->editar($id, ['quantidade' => 5])->assertOk()->assertJsonPath('data.quantidade', 5);
        $this->assertSame(5, $this->reservado($this->mouse));

        $this->editar($id, ['quantidade' => 1])->assertOk();
        $this->assertSame(1, $this->reservado($this->mouse));

        $this->assertSame(
            [[Movimentacao::TIPO_RESERVA, 2], [Movimentacao::TIPO_RESERVA, 3], [Movimentacao::TIPO_CANCELAMENTO_RESERVA, 4]],
            Movimentacao::where('reserva_id', $id)->orderBy('id')->get()->map(fn ($m) => [$m->tipo, $m->quantidade])->all()
        );
    }

    public function test_trocar_o_item_libera_o_antigo_e_reserva_o_novo(): void
    {
        $id = $this->reservar(2);

        $this->editar($id, ['item_id' => $this->teclado->id, 'quantidade' => 3])
            ->assertOk()->assertJsonPath('data.item.id', $this->teclado->id);

        $this->assertSame(0, $this->reservado($this->mouse));
        $this->assertSame(3, $this->reservado($this->teclado));
    }

    public function test_edicao_respeita_o_saldo_disponivel(): void
    {
        $id = $this->reservar(2);

        $this->editar($id, ['quantidade' => 11])->assertStatus(422);
        $this->assertSame(2, $this->reservado($this->mouse));

        // Os 2 já reservados por ela contam a favor.
        $this->editar($id, ['quantidade' => 10])->assertOk();
        $this->assertSame(10, $this->reservado($this->mouse));
    }

    public function test_retirada_entregue_ou_cancelada_nao_pode_ser_editada(): void
    {
        $entregue = $this->reservar();
        $this->postJson("/api/reservas/$entregue/confirmar")->assertOk();
        $cancelada = $this->reservar();
        $this->postJson("/api/reservas/$cancelada/cancelar")->assertOk();

        foreach ([$entregue, $cancelada] as $id) {
            $this->editar($id, ['quantidade' => 1, 'solicitante' => 'Setor: TI'])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Só dá para editar retiradas que ainda aguardam retirada.');
        }

        $this->assertSame(2, Reserva::find($entregue)->quantidade);
        $this->assertSame('Setor: RH', Reserva::find($cancelada)->solicitante);
    }

    public function test_edicao_para_clinica_nao_aceita_setor_do_predio(): void
    {
        $id = $this->reservar();

        $this->editar($id, ['clinica_id' => $this->norte, 'solicitante' => 'Setor: RH'])
            ->assertStatus(422)->assertJsonPath('errors.solicitante.0', 'Setor do prédio só vale para a Sede.');
    }

    public function test_troca_para_item_que_a_mesma_tarefa_do_auvo_ja_reservou_e_recusada(): void
    {
        $ledger = app(LedgerService::class);
        $mouse = $ledger->reservar($this->mouse, 2, 'Ana (Tarefa Auvo #500)', 'Trocar o mouse', 500, $this->sede);
        $ledger->reservar($this->teclado, 2, 'Ana (Tarefa Auvo #500)', 'Trocar o mouse', 500, $this->sede);

        $this->editar($mouse->id, ['item_id' => $this->teclado->id, 'solicitante' => 'Ana (Tarefa Auvo #500)'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Esta tarefa do Auvo já tem uma retirada de "Teclado ABNT2". Escolha outro item.');

        $this->assertSame($this->mouse->id, Reserva::find($mouse->id)->item_id);
        $this->assertSame(2, $this->mouse->estoque()->first()->saldo_reservado);
        $this->assertSame(2, $this->teclado->estoque()->first()->saldo_reservado);
    }

    public function test_retirada_de_clinica_desativada_continua_editavel_na_mesma_clinica(): void
    {
        $id = $this->postJson('/api/reservas', [
            'item_id' => $this->mouse->id, 'quantidade' => 2, 'clinica_id' => $this->norte,
            'solicitante' => 'Dra. Paula', 'observacao' => 'Entrega na clínica',
        ])->assertCreated()->json('data.id');
        Clinica::whereKey($this->norte)->update(['ativa' => false]);

        $this->editar($id, ['quantidade' => 1, 'clinica_id' => $this->norte, 'solicitante' => 'Dra. Paula'])->assertOk();
        $this->assertSame(1, Reserva::find($id)->quantidade);

        // Para outra retirada, a clínica desativada não pode ser escolhida.
        $outra = $this->reservar();
        $this->editar($outra, ['clinica_id' => $this->norte, 'solicitante' => 'Dra. Paula'])
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Clínica inexistente ou desativada.');
    }

    public function test_entrega_numa_clinica_nao_aceita_retirada_de_setor_do_predio(): void
    {
        $id = $this->reservar(); // Sede, "Setor: RH"

        $this->postJson("/api/reservas/$id/confirmar", ['clinica_id' => $this->norte])
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Setor do prédio só vale para a Sede.');
        $this->assertSame(Reserva::STATUS_RESERVADO, Reserva::find($id)->status);

        $this->postJson("/api/reservas/$id/confirmar", ['clinica_id' => $this->sede])->assertOk();
    }

    public function test_na_sede_a_retirada_e_sempre_na_sala_do_ti(): void
    {
        $dados = ['item_id' => $this->mouse->id, 'quantidade' => 1, 'clinica_id' => $this->sede, 'solicitante' => 'Setor: RH'];

        $this->postJson('/api/reservas', $dados + ['observacao' => 'Entrega na clínica — levar no 3º andar'])
            ->assertStatus(422)->assertJsonPath('errors.observacao.0', 'Na Sede a retirada é sempre na sala do TI.');
        $id = $this->postJson('/api/reservas', $dados + ['observacao' => 'Retirada na sala do TI'])->assertCreated()->json('data.id');
        $this->editar($id, $dados + ['observacao' => 'Entrega na clínica'])->assertStatus(422);
    }

    public function test_retirada_cancelada_por_engano_pode_ser_reaberta(): void
    {
        $id = $this->reservar(3);
        $this->postJson("/api/reservas/$id/cancelar")->assertOk();
        $this->assertSame(0, $this->reservado($this->mouse));

        $this->postJson("/api/reservas/$id/reabrir")->assertOk()->assertJsonPath('data.status', Reserva::STATUS_RESERVADO);
        $this->assertSame(3, $this->reservado($this->mouse));
        $this->assertSame(Movimentacao::TIPO_RESERVA, Movimentacao::where('reserva_id', $id)->latest('id')->value('tipo'));

        // Só a cancelada volta.
        $this->postJson("/api/reservas/$id/reabrir")
            ->assertStatus(422)->assertJsonPath('message', 'Só retirada cancelada pode ser reaberta.');
        $this->postJson("/api/reservas/$id/confirmar")->assertOk();
        $this->postJson("/api/reservas/$id/reabrir")->assertStatus(422);
    }

    public function test_reabrir_respeita_saldo_auditoria_e_item_inativo(): void
    {
        $id = $this->reservar(8);
        $this->postJson("/api/reservas/$id/cancelar")->assertOk();
        $outra = $this->reservar(5); // sobram 5 disponíveis, menos que as 8 da reaberta
        $this->postJson("/api/reservas/$id/reabrir")->assertStatus(422);
        $this->assertSame(Reserva::STATUS_CANCELADO, Reserva::find($id)->status);

        $this->postJson("/api/reservas/$outra/cancelar")->assertOk();
        $this->mouse->delete();
        $this->postJson("/api/reservas/$id/reabrir")
            ->assertStatus(422)->assertJsonPath('message', 'O item desta retirada foi inativado.');
        $this->mouse->restore();

        $this->postJson('/api/auditorias/iniciar', ['categoria_id' => $this->mouse->categoria_id])->assertCreated();
        $this->postJson("/api/reservas/$id/reabrir")->assertStatus(423);
    }

    public function test_lista_de_finalizadas_mostra_a_saida_estornada(): void
    {
        $entregue = $this->reservar(1);
        $this->postJson("/api/reservas/$entregue/confirmar")->assertOk();
        $estornada = $this->reservar(1);
        $this->postJson("/api/reservas/$estornada/confirmar")->assertOk();
        $saida = Movimentacao::where('reserva_id', $estornada)->where('tipo', Movimentacao::TIPO_SAIDA)->value('id');
        $this->postJson('/api/estoque/estorno', ['movimentacao_id' => $saida, 'justificativa' => 'Devolvido pelo setor'])->assertCreated();
        $cancelada = $this->reservar(1);
        $this->postJson("/api/reservas/$cancelada/cancelar")->assertOk();
        $this->reservar(1); // aguardando retirada não entra

        $lista = collect($this->getJson('/api/reservas?status=finalizadas')->assertOk()->json('data'));

        $this->assertSame([$cancelada, $estornada, $entregue], $lista->pluck('id')->all());
        $this->assertSame([false, true, false], $lista->pluck('saida_estornada')->all());
    }

    public function test_finalizadas_vem_na_ordem_em_que_foram_finalizadas(): void
    {
        $criadaAntes = $this->reservar(1);
        $criadaDepois = $this->reservar(1);
        $this->postJson("/api/reservas/$criadaDepois/confirmar")->assertOk();
        $this->travel(5)->minutes();
        $this->postJson("/api/reservas/$criadaAntes/cancelar")->assertOk();

        $ids = collect($this->getJson('/api/reservas?status=finalizadas')->assertOk()->json('data'))->pluck('id')->all();

        // A cancelada agora há pouco vem primeiro, mesmo tendo sido criada antes.
        $this->assertSame([$criadaAntes, $criadaDepois], $ids);
    }

    public function test_aviso_de_retirada_ja_finalizada_diz_a_situacao(): void
    {
        $entregue = $this->reservar();
        $this->postJson("/api/reservas/$entregue/confirmar")->assertOk();
        $cancelada = $this->reservar();
        $this->postJson("/api/reservas/$cancelada/cancelar")->assertOk();

        $this->postJson("/api/reservas/$entregue/confirmar")->assertStatus(422)->assertJsonPath('message', 'Esta retirada já foi entregue.');
        $this->postJson("/api/reservas/$cancelada/cancelar")->assertStatus(422)->assertJsonPath('message', 'Esta retirada já foi cancelada.');
    }
}
