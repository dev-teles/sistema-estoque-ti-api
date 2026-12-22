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
}
