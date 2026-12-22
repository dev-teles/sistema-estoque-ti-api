<?php

namespace Tests\Feature;

use App\Exceptions\RegraNegocioException;
use App\Models\Categoria;
use App\Models\Clinica;
use App\Models\Item;
use App\Models\Movimentacao;
use App\Models\Reserva;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClinicaTest extends TestCase
{
    use RefreshDatabase;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $categoria = Categoria::create(['nome' => 'Periféricos']);
        $this->item = Item::create([
            'categoria_id' => $categoria->id,
            'nome' => 'Mouse USB',
            'quantidade_minima' => 0,
            'lead_time_dias' => 0,
        ]);
    }

    private function sede(): Clinica
    {
        return Clinica::where('sede', true)->firstOrFail();
    }

    private function gestor(): User
    {
        return User::factory()->gestor()->create();
    }

    private function novaClinica(string $nome, bool $ativa = true): Clinica
    {
        return Clinica::withoutEvents(fn () => Clinica::forceCreate(['nome' => $nome, 'ativa' => $ativa]));
    }

    /** Operador logado com 10 unidades do item em estoque. */
    private function operadorComEstoque(): User
    {
        $operador = User::factory()->operador()->create();
        $this->actingAs($operador, 'jwt');
        $this->postJson('/api/estoque/entrada', ['item_id' => $this->item->id, 'quantidade' => 10])->assertCreated();

        return $operador;
    }

    private function saldoFisico(): int
    {
        return $this->item->estoque()->first()->saldo_fisico;
    }

    public function test_saida_por_uso_exige_clinica_ativa(): void
    {
        $inativa = $this->novaClinica('Clínica Fechada', false);
        $this->operadorComEstoque();
        $saida = ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo'];

        $this->postJson('/api/estoque/saida', $saida)
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Escolha a clínica ou a Sede.');
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $inativa->id])
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Clínica inexistente ou desativada.');
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $this->sede()->id])
            ->assertCreated()->assertJsonPath('data.clinica.nome', 'Sede Grupo RioMais');

        $this->assertSame(9, $this->saldoFisico());
    }

    public function test_saida_por_dano_dispensa_clinica(): void
    {
        $this->operadorComEstoque();

        $dados = $this->postJson('/api/estoque/saida', [
            'item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'dano', 'justificativa' => 'Cabo rompido',
        ])->assertCreated()->json('data');

        $this->assertArrayHasKey('clinica', $dados);
        $this->assertNull($dados['clinica']);
    }

    public function test_transferencia_com_clinica_dispensa_setor_e_pessoa(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();

        $this->postJson('/api/estoque/saida', [
            'item_id' => $this->item->id, 'quantidade' => 2, 'motivo' => 'transferencia', 'clinica_id' => $norte->id,
        ])->assertCreated()->assertJsonPath('data.clinica.id', $norte->id);
    }

    public function test_setor_do_predio_so_vale_para_baixa_na_sede(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $saida = ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo'];

        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $norte->id, 'destino' => 'Setor: RH • Pessoa: Ana'])
            ->assertStatus(422)->assertJsonPath('errors.destino.0', 'Setor do prédio só vale para a Sede.');
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $norte->id, 'destino' => 'Dra. Ana'])->assertCreated();
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $this->sede()->id, 'destino' => 'Setor: RH'])->assertCreated();

        $this->assertSame(8, $this->saldoFisico());
    }

    public function test_reserva_para_clinica_nao_aceita_setor_do_predio(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $reserva = ['item_id' => $this->item->id, 'quantidade' => 1, 'clinica_id' => $norte->id];

        $this->postJson('/api/reservas', $reserva + ['solicitante' => 'Setor: Financeiro'])
            ->assertStatus(422)->assertJsonPath('errors.solicitante.0', 'Setor do prédio só vale para a Sede.');
        $this->postJson('/api/reservas', $reserva + ['solicitante' => 'Clínica Norte'])->assertCreated();
    }

    public function test_servico_recusa_saida_sem_clinica(): void
    {
        $this->operadorComEstoque();

        try {
            app(LedgerService::class)->saida($this->item, 1, 'consumo');
            $this->fail('Esperava RegraNegocioException para saída sem clínica.');
        } catch (RegraNegocioException $e) {
            $this->assertSame('Informe a clínica ou a Sede para dar baixa.', $e->getMessage());
        }

        $this->assertSame(10, $this->saldoFisico());
    }

    public function test_reserva_da_tela_exige_clinica_e_a_baixa_herda(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $reserva = ['item_id' => $this->item->id, 'quantidade' => 3, 'solicitante' => 'Recepção'];

        $this->postJson('/api/reservas', $reserva)
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Escolha a clínica ou a Sede.');
        $id = $this->postJson('/api/reservas', $reserva + ['clinica_id' => $norte->id])
            ->assertCreated()->assertJsonPath('data.clinica.id', $norte->id)->json('data.id');

        $this->postJson("/api/reservas/{$id}/confirmar")->assertOk()->assertJsonPath('data.status', 'entregue');

        $saida = Movimentacao::where('reserva_id', $id)->where('tipo', Movimentacao::TIPO_SAIDA)->firstOrFail();
        $this->assertSame($norte->id, $saida->clinica_id);
    }

    public function test_reserva_sem_clinica_pede_clinica_na_confirmacao(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $reserva = app(LedgerService::class)->reservar($this->item, 2, 'Ana'); // como chega do webhook do Auvo

        $this->postJson("/api/reservas/{$reserva->id}/confirmar")
            ->assertStatus(422)->assertJsonPath('message', 'Informe a clínica para confirmar a entrega.');
        $this->assertSame(Reserva::STATUS_RESERVADO, $reserva->fresh()->status);
        $this->assertSame(10, $this->saldoFisico());

        $this->postJson("/api/reservas/{$reserva->id}/confirmar", ['clinica_id' => $norte->id])
            ->assertOk()->assertJsonPath('data.clinica.id', $norte->id);

        $saida = Movimentacao::where('reserva_id', $reserva->id)->where('tipo', Movimentacao::TIPO_SAIDA)->firstOrFail();
        $this->assertSame($norte->id, $saida->clinica_id);
        $this->assertSame(8, $this->saldoFisico());
    }

    public function test_reserva_com_clinica_desativada_depois_ainda_confirma(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $id = $this->postJson('/api/reservas', [
            'item_id' => $this->item->id, 'quantidade' => 1, 'solicitante' => 'Recepção', 'clinica_id' => $norte->id,
        ])->assertCreated()->json('data.id');

        Clinica::withoutEvents(fn () => $norte->forceFill(['ativa' => false])->save());

        $this->postJson("/api/reservas/{$id}/confirmar")->assertOk()->assertJsonPath('data.clinica.id', $norte->id);
    }

    public function test_estorno_herda_a_clinica_da_saida(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $gestor = $this->gestor();
        $this->operadorComEstoque();
        $saidaId = $this->postJson('/api/estoque/saida', [
            'item_id' => $this->item->id, 'quantidade' => 2, 'motivo' => 'consumo', 'clinica_id' => $norte->id,
        ])->assertCreated()->json('data.id');

        $this->actingAs($gestor, 'jwt');
        $this->postJson('/api/estoque/estorno', ['movimentacao_id' => $saidaId, 'justificativa' => 'Saída lançada na clínica errada'])
            ->assertCreated()->assertJsonPath('data.clinica.id', $norte->id);
    }

    public function test_historico_filtra_por_clinica(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $this->operadorComEstoque();
        $saida = ['item_id' => $this->item->id, 'quantidade' => 1, 'motivo' => 'consumo'];
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $this->sede()->id])->assertCreated();
        $this->postJson('/api/estoque/saida', $saida + ['clinica_id' => $norte->id])->assertCreated();

        $this->getJson("/api/movimentacoes?clinica_id={$norte->id}")->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.clinica.nome', 'Clínica Norte');
    }

    public function test_fechamento_mensal_traz_consumo_por_clinica(): void
    {
        $norte = $this->novaClinica('Clínica Norte');
        $gestor = $this->gestor();
        $operador = $this->operadorComEstoque();
        $saida = fn (int $qtd, ?int $clinica, string $motivo = 'consumo') => $this->postJson('/api/estoque/saida', array_filter([
            'item_id' => $this->item->id, 'quantidade' => $qtd, 'motivo' => $motivo, 'clinica_id' => $clinica,
            'justificativa' => $motivo === 'dano' ? 'Quebrou na instalação' : null,
        ]))->assertCreated()->json('data.id');

        $saida(3, $this->sede()->id);
        $saida(2, $this->sede()->id);
        $saida(2, $norte->id);
        $estornada = $saida(1, $norte->id);
        $saida(1, null, 'dano');

        // Baixa de antes das clínicas: gravada sem clinica_id.
        Movimentacao::forceCreate([
            'item_id' => $this->item->id, 'user_id' => $operador->id, 'tipo' => Movimentacao::TIPO_SAIDA, 'motivo' => 'consumo',
            'quantidade' => 1, 'delta_fisico' => -1, 'delta_reservado' => 0, 'saldo_fisico_apos' => 0, 'saldo_reservado_apos' => 0,
        ]);

        $this->actingAs($gestor, 'jwt');
        $this->postJson('/api/estoque/estorno', ['movimentacao_id' => $estornada, 'justificativa' => 'Saída lançada em duplicidade'])
            ->assertCreated();

        $porClinica = $this->getJson('/api/relatorios/mensal')->assertOk()->json('data.por_clinica');

        $this->assertSame([
            ['Sede Grupo RioMais', 'Mouse USB', 5],
            ['Clínica Norte', 'Mouse USB', 2],
            ['Não informada', 'Mouse USB', 1],
        ], array_map(fn ($l) => [$l['clinica'], $l['item'], $l['quantidade']], $porClinica));
        $this->assertSame([$this->sede()->id, $norte->id, null], array_column($porClinica, 'clinica_id'));
    }

    public function test_sede_ja_vem_cadastrada_e_aparece_primeiro(): void
    {
        $this->actingAs($this->gestor(), 'jwt');
        $this->postJson('/api/clinicas', ['nome' => 'Alfa Clínica'])->assertCreated();

        $this->getJson('/api/clinicas')->assertOk()
            ->assertJsonPath('data.0.nome', 'Sede Grupo RioMais')
            ->assertJsonPath('data.0.sede', true)
            ->assertJsonPath('data.1.nome', 'Alfa Clínica');
    }

    public function test_operador_lista_mas_nao_cadastra_clinica(): void
    {
        $this->actingAs(User::factory()->operador()->create(), 'jwt');

        $this->getJson('/api/clinicas')->assertOk();
        $this->postJson('/api/clinicas', ['nome' => 'Clínica X'])->assertForbidden();
    }

    public function test_gestor_cadastra_renomeia_e_desativa_clinica(): void
    {
        $this->actingAs($this->gestor(), 'jwt');

        $id = $this->postJson('/api/clinicas', ['nome' => 'Clínica Centr', 'endereco' => 'Centro'])
            ->assertCreated()->json('data.id');

        $this->putJson("/api/clinicas/{$id}", ['nome' => 'Clínica Centro', 'ativa' => false])
            ->assertOk()
            ->assertJsonPath('data.nome', 'Clínica Centro')
            ->assertJsonPath('data.ativa', false);

        $this->assertNotContains('Clínica Centro', $this->getJson('/api/clinicas')->json('data.*.nome'));
        $this->assertContains('Clínica Centro', $this->getJson('/api/clinicas?todas=1')->json('data.*.nome'));

        $this->postJson('/api/clinicas', ['nome' => 'Clínica Centro'])
            ->assertStatus(422)->assertJsonValidationErrors('nome');
    }

    public function test_sede_nao_pode_ser_desativada(): void
    {
        $this->actingAs($this->gestor(), 'jwt');

        $this->putJson("/api/clinicas/{$this->sede()->id}", ['ativa' => false])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A Sede não pode ser desativada.');

        $this->assertTrue($this->sede()->ativa);
    }
}
