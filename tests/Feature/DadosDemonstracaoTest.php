<?php

namespace Tests\Feature;

use App\Models\Clinica;
use App\Models\Movimentacao;
use App\Models\Reserva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DadosDemonstracaoTest extends TestCase
{
    use RefreshDatabase;

    /** Os 45 dias de demonstração pulam fins de semana: o resultado não pode depender do dia em que o seeder roda. */
    public static function diasDaSemana(): array
    {
        $dias = [];
        foreach (['segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado', 'domingo'] as $i => $nome) {
            $dias[$nome] = [Carbon::parse('2026-12-21 10:00')->addDays($i)->toDateTimeString()];
        }

        return $dias;
    }

    #[DataProvider('diasDaSemana')]
    public function test_dados_de_demonstracao_dao_baixa_com_clinica(string $hoje): void
    {
        Carbon::setTestNow($hoje);
        $this->seed();

        $saidas = Movimentacao::where('tipo', Movimentacao::TIPO_SAIDA)->get();
        $this->assertNotEmpty($saidas);
        $this->assertTrue($saidas->where('motivo', '!=', 'dano')->every(fn ($m) => $m->clinica_id !== null));
        $this->assertGreaterThan(1, Clinica::count());
        $this->assertTrue(Reserva::whereNull('clinica_id')->exists(), 'Uma reserva sem clínica demonstra o caso do Auvo.');

        // Setor do prédio só na Sede; nas clínicas SupraMed o vínculo é a supervisora.
        $sedeId = Clinica::where('sede', true)->value('id');
        $this->assertSame('Sede Grupo RioMais', Clinica::find($sedeId)->nome);
        $this->assertSame(3, Clinica::where('nome', 'like', 'SupraMed %')->count());
        $nasClinicas = $saidas->filter(fn ($m) => $m->clinica_id && $m->clinica_id !== $sedeId);
        $this->assertNotEmpty($nasClinicas);
        $this->assertTrue($nasClinicas->every(fn ($m) => str_starts_with((string) $m->destino, 'Supervisora: ')));

        // Forma de retirada: na Sede sempre na sala do TI; numa clínica, pode ser entregue lá.
        $this->assertSame('Retirada na sala do TI', Reserva::where('clinica_id', $sedeId)->first()->observacao);
        $this->assertSame('Entrega na clínica', Reserva::where('clinica_id', '!=', $sedeId)->first()->observacao);
    }
}
