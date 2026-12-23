<?php

namespace App\Services;

use App\Exceptions\RegraNegocioException;
use App\Models\Clinica;
use App\Models\Equipamento;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Importa equipamentos de uma planilha com as colunas Setor, Patrimônio e Equipamento. Tudo entra na Sede. */
class ImportacaoEquipamentos
{
    private const COLUNAS = ['setor', 'patrimonio', 'equipamento'];

    private const MAX_LINHAS = 2000;

    /** Mesma lista oferecida pela tela (src/utils/alocacao.ts). */
    private const SETORES_PADRAO = [
        'TI', 'Financeiro', 'RH', 'Comercial', 'Diretoria', 'Recepção', 'Operações',
        'Atendimento', 'Marketing', 'Logística', 'Sala de Reuniões',
    ];

    public function __construct(private PlanilhaXlsx $planilha) {}

    /**
     * Lê e classifica a planilha, sem gravar.
     *
     * @return array{encontrados: int, novos: list<array>, ignorados: list<array>, avisos: list<string>}
     */
    public function analisar(string $caminho): array
    {
        $linhas = $foraDasColunas = [];
        $temCabecalho = false;

        $abas = $this->planilha->ler($caminho);
        foreach ($abas as $aba) {
            if (! $cabecalho = $this->acharCabecalho($aba['linhas'])) {
                continue;
            }
            $temCabecalho = true;
            [$linhaCabecalho, $colunas] = $cabecalho;

            foreach ($aba['linhas'] as $numero => $celulas) {
                if ($numero <= $linhaCabecalho) {
                    continue;
                }
                if ($fora = array_diff_key($celulas, array_flip($colunas))) {
                    $foraDasColunas[] = $fora;
                }

                $setor = $this->vazioSeMarcador($celulas[$colunas['setor']] ?? '');
                $patrimonio = $this->vazioSeMarcador($celulas[$colunas['patrimonio']] ?? '');
                $nome = $this->vazioSeMarcador($celulas[$colunas['equipamento']] ?? '');
                if ($patrimonio === null && $nome === null) {
                    continue;
                }

                $observacoes = array_filter(array_map(fn ($c) => $aba['comentarios'][$c.$numero] ?? null, $colunas));
                $linhas[] = [
                    'local' => (count($abas) > 1 ? "aba {$aba['nome']}, " : '')."linha $numero",
                    'patrimonio' => $patrimonio === null ? null : $this->normalizarPatrimonio($patrimonio),
                    'modelo' => $nome,
                    'tipo' => $nome === null ? null : $this->tipoPeloNome($nome),
                    'setor' => $setor,
                    'pessoa' => null,
                    'observacao' => $observacoes ? Str::limit(implode(' / ', $observacoes), 490) : null,
                ];
            }
        }

        if (! $temCabecalho) {
            throw new RegraNegocioException('Não encontrei as colunas Setor, Patrimônio e Equipamento na planilha.');
        }
        if (count($linhas) > self::MAX_LINHAS) {
            throw new RegraNegocioException('A planilha tem mais de '.self::MAX_LINHAS.' equipamentos. Divida em arquivos menores.');
        }

        $linhas = $this->separarSetorEPessoa($linhas);
        $resultado = $this->classificar($linhas);
        $avisos = $this->avisos($foraDasColunas, $linhas);
        $semSetor = array_filter($resultado['novos'], fn ($l) => $l['setor'] === Equipamento::SEM_SETOR && $l['pessoa'] !== null);
        if ($semSetor) {
            $avisos[] = 'Não reconheci o setor de: '.implode(', ', array_unique(array_column($semSetor, 'pessoa')))
                .'. O texto entra como pessoa, em "'.Equipamento::SEM_SETOR.'"; ajuste depois em "Editar / Transferir".';
        }

        return ['encontrados' => count($linhas)] + $resultado + ['avisos' => $avisos];
    }

    /** Grava os equipamentos novos: ou todos, ou nenhum. */
    public function importar(string $caminho, ?int $userId): array
    {
        $analise = $this->analisar($caminho);
        $agora = now();
        $sede = Clinica::where('sede', true)->value('id');

        $registros = array_map(fn (array $l) => [
            'clinica_id' => $sede,
            'patrimonio' => $l['patrimonio'],
            'modelo' => $l['modelo'],
            'tipo' => $l['tipo'],
            'setor' => $l['setor'],
            'pessoa' => $l['pessoa'],
            'status' => 'em_uso',
            'observacao' => $l['observacao'],
            'user_id' => $userId,
            'created_at' => $agora,
            'updated_at' => $agora,
        ], $analise['novos']);

        try {
            DB::transaction(function () use ($registros) {
                foreach (array_chunk($registros, 200) as $lote) {
                    Equipamento::insert($lote);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new RegraNegocioException('Parte destes equipamentos acabou de ser cadastrada. Nada foi importado; confira a prévia novamente.', 409);
        }

        return ['importados' => count($registros), 'ignorados' => count($analise['ignorados'])];
    }

    /** @return array{novos: list<array>, ignorados: list<array>} */
    private function classificar(array $linhas): array
    {
        $cadastrados = [];
        foreach (array_chunk(array_filter(array_column($linhas, 'patrimonio')), 500) as $lote) {
            foreach (Equipamento::whereIn('patrimonio', $lote)->pluck('patrimonio') as $p) {
                $cadastrados[$p] = true;
            }
        }

        $novos = $ignorados = $vistos = [];
        foreach ($linhas as $l) {
            $patrimonio = $l['patrimonio'];
            $motivo = match (true) {
                $patrimonio === null => 'Sem número de patrimônio',
                $l['modelo'] === null => 'Sem nome do equipamento',
                ! preg_match('/^\d{4}$/', $patrimonio) => 'O patrimônio deve ter até 4 dígitos',
                mb_strlen($l['modelo']) > 150 || mb_strlen($l['setor']) > 100 || mb_strlen((string) $l['pessoa']) > 150 => 'Texto longo demais',
                isset($vistos[$patrimonio]) => "Patrimônio repetido na planilha ({$vistos[$patrimonio]})",
                isset($cadastrados[$patrimonio]) => 'Patrimônio já cadastrado',
                default => null,
            };

            if ($motivo) {
                $ignorados[] = $l + ['motivo' => $motivo];
            } else {
                $vistos[$patrimonio] = $l['local'];
                $novos[] = $l;
            }
        }

        return ['novos' => $novos, 'ignorados' => $ignorados];
    }

    /** @return array{0: int, 1: array<string, string>}|null [linha, [campo => coluna]] */
    private function acharCabecalho(array $linhas): ?array
    {
        foreach ($linhas as $numero => $celulas) {
            $colunas = [];
            foreach ($celulas as $coluna => $valor) {
                $titulo = Str::lower(Str::ascii($valor));
                foreach (self::COLUNAS as $campo) {
                    if (! isset($colunas[$campo]) && str_contains($titulo, $campo)) {
                        $colunas[$campo] = $coluna;
                        break;
                    }
                }
            }
            if (count($colunas) === count(self::COLUNAS)) {
                return [$numero, $colunas];
            }
        }

        return null;
    }

    /** O cadastro usa sempre 4 dígitos; o Excel descarta os zeros à esquerda (0702 vira 702). */
    private function normalizarPatrimonio(string $valor): string
    {
        $valor = preg_replace('/\s+/', '', $valor);

        return ctype_digit($valor) ? str_pad(ltrim($valor, '0'), 4, '0', STR_PAD_LEFT) : $valor;
    }

    private function tipoPeloNome(string $nome): string
    {
        $nome = $this->chave($nome);

        return match (true) {
            str_contains($nome, 'notebook') => 'notebook',
            str_contains($nome, 'impressora') => 'impressora',
            default => 'outro',
        };
    }

    /**
     * A planilha mistura setor e pessoa na mesma célula ("FINANCEIRO ANA"). O setor é, nesta ordem:
     *  1. um setor já cadastrado ou da lista padrão;
     *  2. um texto que aparece sozinho em uma linha e no começo de outra ("SAC" e "SAC ANA");
     *  3. o começo comum a textos diferentes ("CALLCENTER SUPRA ANA" e "CALLCENTER SUPRA BIA").
     * O que não se encaixa vai para a pessoa, e a prévia avisa.
     */
    private function separarSetorEPessoa(array $linhas): array
    {
        $conhecidos = [];
        $cadastrados = Equipamento::whereNotNull('setor')->distinct()->orderBy('setor')->pluck('setor');
        foreach ([...$cadastrados, ...self::SETORES_PADRAO] as $setor) {
            $conhecidos[$this->chave($setor)] ??= $setor;
        }

        $textos = array_values(array_filter(array_column($linhas, 'setor'), fn ($t) => $t !== null));
        $usos = $variantes = [];
        foreach ($textos as $texto) {
            foreach ($this->comecos($texto) as $comeco => $resto) {
                $chave = $this->chave($comeco);
                $usos[$chave] = ($usos[$chave] ?? 0) + 1;
                $variantes[$chave][$this->chave($texto)] = true;
            }
        }
        foreach ($textos as $texto) {
            if ($usos[$this->chave($texto)] > 1) {
                $conhecidos[$this->chave($texto)] ??= $texto;
            }
        }

        foreach ($linhas as &$linha) {
            if ($linha['setor'] === null) {
                $linha['setor'] = Equipamento::SEM_SETOR;

                continue;
            }

            $texto = $linha['setor'];
            $setor = $pessoa = null;
            foreach ($this->comecos($texto) as $comeco => $resto) {
                $chave = $this->chave($comeco);
                if (isset($conhecidos[$chave])) {
                    [$setor, $pessoa] = [$conhecidos[$chave], $resto];
                    break;
                }
                if (count($variantes[$chave]) > 1) {
                    [$setor, $pessoa] = [$comeco, $resto]; // continua: vale o começo comum mais longo
                }
            }
            if ($setor === null) {
                [$setor, $pessoa] = [Equipamento::SEM_SETOR, $texto];
            }
            [$linha['setor'], $linha['pessoa']] = [$setor, $pessoa];
        }

        return $linhas;
    }

    /** @return array<string, string|null> "A B C" => ['A' => 'B C', 'A B' => 'C', 'A B C' => null] */
    private function comecos(string $texto): array
    {
        $palavras = explode(' ', $texto);
        $comecos = [];
        for ($n = 1; $n <= count($palavras); $n++) {
            $resto = preg_replace('/^[\s\-–\/]+|[\s\-–\/]+$/u', '', implode(' ', array_slice($palavras, $n)));
            $comecos[implode(' ', array_slice($palavras, 0, $n))] = $resto === '' ? null : $resto;
        }

        return $comecos;
    }

    /** Compara sem diferenciar acentos nem maiúsculas. */
    private function chave(string $texto): string
    {
        return Str::lower(Str::ascii($texto));
    }

    /** "?" e "-" são usados na planilha para "não sei" / "não tem". */
    private function vazioSeMarcador(string $valor): ?string
    {
        return preg_match('/^([\s?.\-–—]*|s\/?n)$/iu', $valor) ? null : $valor;
    }

    /** O que está fora das três colunas não é importado; avisa para que nada se perca em silêncio. */
    private function avisos(array $foraDasColunas, array $linhas): array
    {
        if (! $total = count($foraDasColunas)) {
            return [];
        }

        $numeros = array_filter(array_merge(...array_map('array_values', $foraDasColunas)), fn ($v) => preg_match('/^\d{2,}$/', $v));
        $numeros = array_map($this->normalizarPatrimonio(...), $numeros);
        $faltando = array_values(array_unique(array_diff($numeros, array_column($linhas, 'patrimonio'))));

        if ($numeros && ! $faltando) {
            return [$total === 1
                ? '1 linha tem um bloco repetido fora das três colunas, que foi ignorado.'
                : "$total linhas têm um bloco repetido fora das três colunas, que foi ignorado."];
        }

        $aviso = $total === 1
            ? '1 linha tem conteúdo fora das três colunas, que não será importado.'
            : "$total linhas têm conteúdo fora das três colunas, que não será importado.";
        if ($faltando) {
            $aviso .= ' Números que não estão na lista principal: '.implode(', ', array_slice($faltando, 0, 20)).(count($faltando) > 20 ? '...' : '.');
        }

        return [$aviso];
    }
}
