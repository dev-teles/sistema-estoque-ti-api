<?php

namespace Tests\Feature;

use App\Models\Clinica;
use App\Models\Equipamento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Todo equipamento fica na Sede (com setor do prédio) ou numa clínica (só com a supervisora). */
class EquipamentoClinicaTest extends TestCase
{
    use RefreshDatabase;

    private int $sede;

    private Clinica $clinica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->gestor()->create(), 'jwt');
        $this->sede = Clinica::where('sede', true)->value('id');
        $this->clinica = Clinica::create(['nome' => 'SupraMed Zona Norte']);
    }

    private function dados(array $mudancas = []): array
    {
        return $mudancas + ['tipo' => 'notebook', 'modelo' => 'NOTEBOOK HP', 'patrimonio' => '2136', 'status' => 'em_uso'];
    }

    private function naClinica(array $mudancas = []): array
    {
        return $this->dados($mudancas + ['clinica_id' => $this->clinica->id, 'pessoa' => 'Renata Alves']);
    }

    public function test_equipamento_precisa_de_um_local(): void
    {
        $this->postJson('/api/equipamentos', $this->dados(['setor' => 'RH']))
            ->assertUnprocessable()->assertJsonValidationErrors('clinica_id');
    }

    public function test_na_sede_o_setor_continua_obrigatorio(): void
    {
        $this->postJson('/api/equipamentos', $this->dados(['clinica_id' => $this->sede]))
            ->assertUnprocessable()->assertJsonValidationErrors('setor');

        $this->postJson('/api/equipamentos', $this->dados(['clinica_id' => $this->sede, 'setor' => 'RH', 'pessoa' => 'Ana']))
            ->assertCreated()
            ->assertJsonPath('data.clinica.nome', 'Sede Grupo RioMais')
            ->assertJsonPath('data.setor', 'RH')
            ->assertJsonPath('data.pessoa', 'Ana');
    }

    public function test_na_clinica_fica_so_a_supervisora(): void
    {
        $this->postJson('/api/equipamentos', $this->naClinica())
            ->assertCreated()
            ->assertJsonPath('data.clinica.nome', 'SupraMed Zona Norte')
            ->assertJsonPath('data.setor', null)
            ->assertJsonPath('data.pessoa', 'Renata Alves');

        $this->postJson('/api/equipamentos', $this->naClinica(['patrimonio' => '2137', 'pessoa' => null]))
            ->assertCreated()->assertJsonPath('data.pessoa', null);
    }

    public function test_clinica_nao_aceita_setor_do_predio(): void
    {
        $this->postJson('/api/equipamentos', $this->naClinica(['setor' => 'RH']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['setor' => 'Setor do prédio só vale para a Sede.']);
    }

    public function test_transfere_da_sede_para_a_clinica(): void
    {
        $id = $this->postJson('/api/equipamentos', $this->dados(['clinica_id' => $this->sede, 'setor' => 'RH', 'pessoa' => 'Ana']))
            ->assertCreated()->json('data.id');

        $this->putJson("/api/equipamentos/$id", $this->naClinica())
            ->assertOk()
            ->assertJsonPath('data.clinica.nome', 'SupraMed Zona Norte')
            ->assertJsonPath('data.setor', null)
            ->assertJsonPath('data.pessoa', 'Renata Alves');
    }

    public function test_clinica_desativada_so_vale_para_quem_ja_esta_nela(): void
    {
        $id = $this->postJson('/api/equipamentos', $this->naClinica())->assertCreated()->json('data.id');
        $this->clinica->update(['ativa' => false]);

        $this->putJson("/api/equipamentos/$id", $this->naClinica(['pessoa' => 'Juliana Prado']))
            ->assertOk()->assertJsonPath('data.pessoa', 'Juliana Prado');

        $this->postJson('/api/equipamentos', $this->naClinica(['patrimonio' => '3000']))
            ->assertUnprocessable()->assertJsonValidationErrors('clinica_id');
    }

    public function test_lista_filtra_por_local_e_busca_pelo_nome_da_clinica(): void
    {
        $this->postJson('/api/equipamentos', $this->dados(['patrimonio' => '1001', 'clinica_id' => $this->sede, 'setor' => 'RH']))->assertCreated();
        $this->postJson('/api/equipamentos', $this->naClinica(['patrimonio' => '1002']))->assertCreated();

        $this->getJson('/api/equipamentos?clinica_id='.$this->clinica->id)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.patrimonio', '1002')
            ->assertJsonPath('data.0.clinica.nome', 'SupraMed Zona Norte');

        $this->getJson('/api/equipamentos?search=Zona Norte')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.patrimonio', '1002');

        // Equipamento de clínica não tem setor: a lista de setores não ganha um vazio.
        $this->getJson('/api/equipamentos')->assertOk()->assertJsonPath('setores', ['RH']);
    }

    public function test_notebook_da_clinica_sem_supervisora_aparece_sem_responsavel(): void
    {
        $this->postJson('/api/equipamentos', $this->naClinica(['pessoa' => null]))->assertCreated();

        $this->getJson('/api/equipamentos?sem_responsavel=1')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(1, Equipamento::whereNull('setor')->count());
    }
}
