<?php

namespace Tests\Feature;

use App\Models\Clinica;
use App\Models\Equipamento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

class EquipamentoTest extends TestCase
{
    use RefreshDatabase;

    private const NS = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private array $temporarios = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->temporarios, 'is_file'));
        parent::tearDown();
    }

    private function entrar(string $perfil): void
    {
        $this->actingAs(User::factory()->{$perfil}()->create(), 'jwt');
    }

    /** Monta um .xlsx mínimo. $celulas: ['A4' => 'texto', 'B6' => 2346]; $comentarios: ['A6' => 'texto']. */
    private function planilha(array $celulas, array $comentarios = [], array $extras = []): UploadedFile
    {
        $linhas = [];
        foreach ($celulas as $ref => $valor) {
            $texto = htmlspecialchars((string) $valor, ENT_XML1);
            $linhas[(int) preg_replace('/\D/', '', $ref)][] = is_string($valor)
                ? "<c r=\"$ref\" t=\"inlineStr\"><is><t>$texto</t></is></c>"
                : "<c r=\"$ref\"><v>".sprintf('%.1f', $valor).'</v></c>';
        }
        $dados = '';
        foreach ($linhas as $n => $celulasDaLinha) {
            $dados .= "<row r=\"$n\">".implode('', $celulasDaLinha).'</row>';
        }

        $partes = [
            'xl/workbook.xml' => '<workbook '.self::NS.'><sheets><sheet name="Página1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="x/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<worksheet '.self::NS."><sheetData>$dados</sheetData></worksheet>",
        ];
        if ($comentarios) {
            $lista = '';
            foreach ($comentarios as $ref => $texto) {
                $lista .= "<threadedComment ref=\"$ref\"><text>$texto</text></threadedComment>";
            }
            $partes['xl/worksheets/_rels/sheet1.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="x/threadedComment" Target="../threadedComments/threadedComment1.xml"/></Relationships>';
            $partes['xl/threadedComments/threadedComment1.xml'] = '<ThreadedComments xmlns="http://schemas.microsoft.com/office/spreadsheetml/2018/threadedcomments">'.$lista.'</ThreadedComments>';
        }

        $this->temporarios[] = $caminho = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($caminho, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (array_merge($partes, $extras) as $nome => $conteudo) {
            $zip->addFromString($nome, $conteudo);
        }
        $zip->close();

        return new UploadedFile($caminho, 'equipamentos ti (1).xlsx', null, null, true);
    }

    /** Mesma estrutura da planilha da equipe: título, cabeçalho na linha 4, setor e pessoa juntos e bloco repetido à direita. */
    private function planilhaDaEquipe(): UploadedFile
    {
        return $this->planilha([
            'A3' => 'EQUIPAMENTOS TI E CIA',
            'A4' => 'SETOR ', 'B4' => 'PATRIMONIO', 'C4' => 'EQUIPAMENTO',
            'A6' => '?', 'B6' => 2346, 'C6' => 'PROJETOR',
            'A7' => 'FINANCEIRO  ANA ', 'B7' => 702, 'C7' => 'NOTEBOOK LENOVO',
            'A8' => 'RH', 'B8' => 626, 'C8' => 'Impressora Brother', 'H8' => 'RH', 'K8' => 626, 'O8' => 'Impressora Brother',
            'A9' => 'RH', 'B9' => 702, 'C9' => 'NOTEBOOK HP',
            'A10' => 'SAC', 'C10' => 'NOTEBOOK DELL',
            'A11' => 'RH', 'B11' => 12345, 'C11' => 'NOTEBOOK ACER',
        ], ['A8' => 'verificar outra listagem']);
    }

    private function novo(array $dados = []): array
    {
        return $dados + ['tipo' => 'notebook', 'modelo' => 'NOTEBOOK HP', 'patrimonio' => '2136', 'setor' => 'RH', 'status' => 'em_uso', 'clinica_id' => Clinica::where('sede', true)->value('id')];
    }

    public function test_previa_mostra_o_resultado_sem_gravar(): void
    {
        $this->entrar('gestor');

        $this->post('/api/equipamentos/importar/previa', ['arquivo' => $this->planilhaDaEquipe()])->assertOk()
            ->assertJsonPath('data.encontrados', 6)
            ->assertJsonCount(3, 'data.novos')
            ->assertJsonPath('data.novos.0', [
                'local' => 'linha 6', 'patrimonio' => '2346', 'modelo' => 'PROJETOR', 'tipo' => 'outro',
                'setor' => 'Sem setor', 'pessoa' => null, 'observacao' => null,
            ])
            ->assertJsonPath('data.novos.1.patrimonio', '0702')
            ->assertJsonPath('data.novos.1.setor', 'Financeiro')
            ->assertJsonPath('data.novos.1.pessoa', 'ANA')
            ->assertJsonPath('data.novos.2.tipo', 'impressora')
            ->assertJsonPath('data.novos.2.observacao', 'verificar outra listagem')
            ->assertJsonPath('data.ignorados.0.motivo', 'Patrimônio repetido na planilha (linha 7)')
            ->assertJsonPath('data.ignorados.1.motivo', 'Sem número de patrimônio')
            ->assertJsonPath('data.ignorados.2.motivo', 'O patrimônio deve ter até 4 dígitos')
            ->assertJsonPath('data.avisos', ['1 linha tem um bloco repetido fora das três colunas, que foi ignorado.']);

        $this->assertSame(0, Equipamento::count());
    }

    public function test_separa_setor_e_pessoa(): void
    {
        $this->entrar('gestor');
        Equipamento::create($this->novo(['setor' => 'Jurídico']));

        $setores = ['VENDAS', 'VENDAS', 'VENDAS BIA', 'CALLCENTER SUPRA CAROL', 'CALLCENTER SUPRA ISABEL', 'Izabela Souza', 'JURIDICO LEO', 'RECEPÇÃO', 'VENDASUL'];
        $celulas = ['A1' => 'Setor', 'B1' => 'Patrimônio', 'C1' => 'Equipamento'];
        foreach ($setores as $i => $texto) {
            $celulas += ['A'.($i + 2) => $texto, 'B'.($i + 2) => 100 + $i, 'C'.($i + 2) => 'NOTEBOOK'];
        }

        $data = $this->post('/api/equipamentos/importar/previa', ['arquivo' => $this->planilha($celulas)])->assertOk()->json('data');

        $this->assertSame([
            ['VENDAS', null], ['VENDAS', null], ['VENDAS', 'BIA'],
            ['CALLCENTER SUPRA', 'CAROL'], ['CALLCENTER SUPRA', 'ISABEL'],
            ['Sem setor', 'Izabela Souza'], ['Jurídico', 'LEO'], ['Recepção', null], ['Sem setor', 'VENDASUL'],
        ], array_map(fn ($l) => [$l['setor'], $l['pessoa']], $data['novos']));
        $this->assertStringContainsString('Izabela Souza, VENDASUL', $data['avisos'][0]);
    }

    public function test_importacao_grava_tudo_na_sede(): void
    {
        $this->entrar('gestor');
        // Equipamento de clínica (sem setor) não atrapalha a leitura dos setores da planilha.
        $clinica = Clinica::create(['nome' => 'SupraMed Centro']);
        $this->postJson('/api/equipamentos', $this->novo(['patrimonio' => '5000', 'setor' => null, 'pessoa' => 'Patrícia Gomes', 'clinica_id' => $clinica->id]))
            ->assertCreated();

        $this->post('/api/equipamentos/importar', ['arquivo' => $this->planilhaDaEquipe()])
            ->assertOk()->assertJsonPath('data.importados', 3);

        $this->assertSame(3, Equipamento::where('clinica_id', Clinica::where('sede', true)->value('id'))->count());
    }

    public function test_importa_e_repetir_nao_duplica_nem_sobrescreve(): void
    {
        $this->entrar('gestor');

        $this->post('/api/equipamentos/importar', ['arquivo' => $this->planilhaDaEquipe()])
            ->assertOk()->assertJsonPath('data.importados', 3);
        $this->assertDatabaseHas('equipamentos', ['patrimonio' => '2346', 'setor' => 'Sem setor', 'status' => 'em_uso']);
        $this->assertDatabaseHas('equipamentos', ['patrimonio' => '0702', 'tipo' => 'notebook', 'user_id' => auth('jwt')->id()]);

        $id = Equipamento::firstWhere('patrimonio', '0702')->id;
        $this->putJson("/api/equipamentos/$id", $this->novo(['patrimonio' => '0702', 'setor' => 'Comercial']))->assertOk();

        $this->post('/api/equipamentos/importar', ['arquivo' => $this->planilhaDaEquipe()])
            ->assertOk()->assertJsonPath('data.importados', 0);
        $this->assertSame(3, Equipamento::count());
        $this->assertSame('Comercial', Equipamento::find($id)->setor);
        $this->getJson('/api/equipamentos?search=702')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/estoque')->assertJsonPath('meta.total', 0);
    }

    public function test_avisa_sobre_numeros_fora_das_colunas_que_nao_estao_na_lista(): void
    {
        $this->entrar('gestor');

        $avisos = $this->post('/api/equipamentos/importar/previa', ['arquivo' => $this->planilha([
            'A1' => 'Setor', 'B1' => 'Patrimônio', 'C1' => 'Equipamento',
            'A2' => 'RH', 'B2' => 10, 'C2' => 'MONITOR', 'H2' => 'TI', 'K2' => 9999, 'L2' => 10,
        ])])->assertOk()->json('data.avisos');

        $this->assertStringEndsWith('lista principal: 9999.', $avisos[0]);
    }

    public function test_recusa_arquivos_invalidos(): void
    {
        $this->entrar('gestor');
        $rota = '/api/equipamentos/importar/previa';

        $this->post($rota, ['arquivo' => $this->planilha(['A1' => 'Nome', 'B1' => 'Valor'])])
            ->assertStatus(422)->assertJsonPath('message', 'Não encontrei as colunas Setor, Patrimônio e Equipamento na planilha.');

        $this->post($rota, ['arquivo' => UploadedFile::fake()->createWithContent('falsa.xlsx', 'isto não é um zip')])->assertStatus(422);
        $this->post($rota, ['arquivo' => UploadedFile::fake()->createWithContent('x.php', '<?php')])->assertStatus(422);

        // Uma planilha válida com outro nome também é recusada: vale a extensão e o nome, não só o conteúdo.
        $bloqueado = 'Tipo ou extensão de arquivo não permitido por motivos de segurança.';
        foreach (['planilha.txt', 'planilha.exe', 'evil.php.xlsx'] as $nome) {
            $valida = $this->planilha(['A1' => 'Setor', 'B1' => 'Patrimônio', 'C1' => 'Equipamento']);
            $arquivo = new UploadedFile($valida->getPathname(), $nome, null, null, true);
            $this->post($rota, ['arquivo' => $arquivo])->assertStatus(422)->assertJsonPath('message', $bloqueado);
        }
        $this->postJson($rota)->assertStatus(422)->assertJsonPath('message', 'Escolha uma planilha .xlsx.');

        // Entidades XML (XXE / expansão exponencial) e conteúdo que descompacta para muito além do arquivo enviado.
        $xxe = '<!DOCTYPE w [<!ENTITY x "y">]><worksheet '.self::NS.'><sheetData/></worksheet>';
        $this->post($rota, ['arquivo' => $this->planilha([], [], ['xl/worksheets/sheet1.xml' => $xxe])])->assertStatus(422);
        $bomba = str_repeat(' ', 12 * 1024 * 1024);
        $this->post($rota, ['arquivo' => $this->planilha([], [], ['xl/worksheets/sheet1.xml' => $bomba])])->assertStatus(422);
    }

    public function test_upload_continua_bloqueado_nas_outras_rotas(): void
    {
        $this->entrar('gestor');

        $this->post('/api/equipamentos', ['arquivo' => $this->planilhaDaEquipe()])
            ->assertStatus(422)->assertJsonPath('message', 'Upload de arquivos não é permitido nesta rota.');
    }

    public function test_cadastro_manual_validacao_e_filtros(): void
    {
        $this->entrar('admin');

        $id = $this->postJson('/api/equipamentos', $this->novo())->assertCreated()->json('data.id');
        $this->postJson('/api/equipamentos', $this->novo())->assertStatus(422)->assertJsonValidationErrors('patrimonio');
        $this->postJson('/api/equipamentos', $this->novo(['patrimonio' => '213']))->assertStatus(422);
        $this->postJson('/api/equipamentos', $this->novo(['patrimonio' => '0055', 'tipo' => 'impressora', 'modelo' => 'CANON']))->assertCreated();

        $this->getJson('/api/equipamentos?search=canon')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/equipamentos?tipo=notebook')->assertJsonPath('data.0.patrimonio', '2136');
        $this->getJson('/api/equipamentos?search[]=x')->assertStatus(422);
        $this->getJson('/api/equipamentos?setor[]=x')->assertStatus(422);

        $this->deleteJson("/api/equipamentos/$id")->assertOk();
        $this->assertSame(1, Equipamento::count());
    }

    public function test_so_o_admin_exclui_equipamento(): void
    {
        $admin = User::factory()->admin()->create(); // antes de entrar: o Operador não cria usuários
        $this->entrar('gestor');
        $id = $this->postJson('/api/equipamentos', $this->novo())->assertCreated()->json('data.id');

        $this->deleteJson("/api/equipamentos/$id")->assertForbidden();
        $this->assertSame(1, Equipamento::count());

        $this->actingAs($admin, 'jwt');
        $this->deleteJson("/api/equipamentos/$id")->assertOk();
    }

    public function test_clinica_desativada_tem_a_mesma_mensagem_das_retiradas(): void
    {
        $this->entrar('gestor');
        $fechada = Clinica::create(['nome' => 'Clínica Fechada']);
        $fechada->forceFill(['ativa' => false])->save();

        $this->postJson('/api/equipamentos', $this->novo(['clinica_id' => $fechada->id, 'setor' => null]))
            ->assertStatus(422)->assertJsonPath('errors.clinica_id.0', 'Clínica inexistente ou desativada.');
    }

    public function test_filtra_equipamentos_sem_responsavel(): void
    {
        $this->entrar('gestor');
        foreach ([
            ['patrimonio' => '0001'], // notebook em uso sem pessoa
            ['patrimonio' => '0002', 'pessoa' => 'ANA'],
            ['patrimonio' => '0003', 'status' => 'disponivel'],
            ['patrimonio' => '0004', 'tipo' => 'impressora'], // de uso do setor
            ['patrimonio' => '0005', 'tipo' => 'impressora', 'setor' => 'Sem setor'], // ninguém sabe onde está
        ] as $dados) {
            Equipamento::create($this->novo($dados));
        }

        $lista = $this->getJson('/api/equipamentos?sem_responsavel=1')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['0001', '0005'], array_column($lista, 'patrimonio'));
        $this->getJson('/api/equipamentos?sem_responsavel=0')->assertJsonPath('meta.total', 5);
        $this->getJson('/api/equipamentos?sem_responsavel=1&tipo=impressora')->assertJsonPath('meta.total', 1);
    }

    public function test_paginas_nao_repetem_nem_pulam_equipamentos(): void
    {
        $this->entrar('admin');
        $agora = now();
        Equipamento::insert(array_map(fn ($n) => $this->novo(['patrimonio' => sprintf('%04d', $n), 'created_at' => $agora, 'updated_at' => $agora]), range(1, 130)));

        $vistos = [];
        foreach ([1, 2] as $pagina) {
            $vistos = array_merge($vistos, array_column($this->getJson("/api/equipamentos?per_page=100&page=$pagina")->json('data'), 'id'));
        }
        $this->assertCount(130, array_unique($vistos));
        $ordenados = $vistos;
        sort($ordenados);
        $this->assertSame($ordenados, $vistos);
    }
}
