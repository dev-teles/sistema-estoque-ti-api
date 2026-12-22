<?php

namespace App\Services;

use App\Exceptions\RegraNegocioException;
use DOMDocument;
use DOMElement;
use ZipArchive;

/**
 * Leitor mínimo de .xlsx (um zip de XMLs): valores e comentários das abas visíveis.
 * O arquivo vem do utilizador, por isso limita o tamanho descompactado e recusa DOCTYPE (entidades XML).
 */
class PlanilhaXlsx
{
    private const MAX_BYTES_POR_PARTE = 5 * 1024 * 1024;

    private ZipArchive $zip;

    /** @var list<string> */
    private array $textos = [];

    /** @return list<array{nome: string, linhas: array<int, array<string, string>>, comentarios: array<string, string>}> */
    public function ler(string $caminho): array
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($caminho, ZipArchive::RDONLY) !== true) {
            throw $this->invalida();
        }

        try {
            $livro = $this->xml('xl/workbook.xml') ?? throw $this->invalida();
            $relacoes = $this->relacoes('xl/workbook.xml');

            $this->textos = [];
            foreach ($this->xml('xl/sharedStrings.xml')?->getElementsByTagNameNS('*', 'si') ?? [] as $si) {
                $this->textos[] = $this->texto($si);
            }

            $abas = [];
            foreach ($livro->getElementsByTagNameNS('*', 'sheet') as $aba) {
                $parte = $relacoes[$this->idRelacao($aba)]['alvo'] ?? null;
                $visivel = in_array($aba->getAttribute('state'), ['', 'visible'], true);
                if ($visivel && $parte && ($xml = $this->xml($parte))) {
                    $abas[] = [
                        'nome' => $aba->getAttribute('name'),
                        'linhas' => $this->linhas($xml),
                        'comentarios' => $this->comentarios($parte),
                    ];
                }
            }

            return $abas;
        } finally {
            $this->zip->close();
        }
    }

    /** @return array<int, array<string, string>> [linha => [coluna => valor]] */
    private function linhas(DOMDocument $xml): array
    {
        $linhas = [];
        $numero = 0;
        foreach ($xml->getElementsByTagNameNS('*', 'row') as $row) {
            $numero = (int) $row->getAttribute('r') ?: $numero + 1;
            $coluna = '';
            foreach ($row->childNodes as $celula) {
                if (! $celula instanceof DOMElement || $celula->localName !== 'c') {
                    continue;
                }
                $referencia = preg_replace('/\d+$/', '', $celula->getAttribute('r'));
                if ($referencia !== '') {
                    $coluna = $referencia;
                } elseif ($coluna === '') {
                    $coluna = 'A';
                } else {
                    $coluna++; // incremento de letras do PHP: Z → AA
                }
                $valor = $this->valor($celula);
                if ($valor !== '') {
                    $linhas[$numero][$coluna] = $valor;
                }
            }
        }

        return $linhas;
    }

    private function valor(DOMElement $celula): string
    {
        $tipo = $celula->getAttribute('t');
        if ($tipo === 'inlineStr') {
            return $this->limpar($this->texto($celula));
        }

        $bruto = $celula->getElementsByTagNameNS('*', 'v')->item(0)?->textContent ?? '';

        return $this->limpar(match (true) {
            $tipo === 's' => $this->textos[(int) $bruto] ?? '',
            $tipo === 'e' => '',
            // Número inteiro gravado como "2346.0" ou "2.346E3".
            $tipo !== 'str' && is_numeric($bruto) && floor((float) $bruto) === (float) $bruto => number_format((float) $bruto, 0, '', ''),
            default => $bruto,
        });
    }

    /** @return array<string, string> [célula => texto] */
    private function comentarios(string $parteDaAba): array
    {
        $modernos = $antigos = [];
        foreach ($this->relacoes($parteDaAba) as $relacao) {
            if (str_ends_with($relacao['tipo'], '/threadedComment')) {
                foreach ($this->xml($relacao['alvo'])?->getElementsByTagNameNS('*', 'threadedComment') ?? [] as $c) {
                    $ref = $c->getAttribute('ref');
                    $texto = $this->limpar($c->getElementsByTagNameNS('*', 'text')->item(0)?->textContent ?? '');
                    $modernos[$ref] = isset($modernos[$ref]) ? $modernos[$ref].' / '.$texto : $texto;
                }
            } elseif (str_ends_with($relacao['tipo'], '/comments')) {
                foreach ($this->xml($relacao['alvo'])?->getElementsByTagNameNS('*', 'comment') ?? [] as $c) {
                    $antigos[$c->getAttribute('ref')] = $this->limpar($this->texto($c));
                }
            }
        }

        // Um comentário moderno também é gravado no formato antigo, com um texto de aviso do Excel.
        return array_filter($modernos + $antigos);
    }

    /** @return array<string, array{tipo: string, alvo: string}> */
    private function relacoes(string $parte): array
    {
        $pasta = dirname($parte);
        $relacoes = [];
        foreach ($this->xml("$pasta/_rels/".basename($parte).'.rels')?->getElementsByTagNameNS('*', 'Relationship') ?? [] as $r) {
            $alvo = $r->getAttribute('Target');
            $partes = [];
            foreach (explode('/', str_starts_with($alvo, '/') ? $alvo : "$pasta/$alvo") as $trecho) {
                if ($trecho === '..') {
                    array_pop($partes);
                } elseif ($trecho !== '' && $trecho !== '.') {
                    $partes[] = $trecho;
                }
            }
            $relacoes[$r->getAttribute('Id')] = ['tipo' => $r->getAttribute('Type'), 'alvo' => implode('/', $partes)];
        }

        return $relacoes;
    }

    private function idRelacao(DOMElement $aba): string
    {
        foreach ($aba->attributes as $atributo) {
            if ($atributo->localName === 'id' && $atributo->namespaceURI) {
                return $atributo->value;
            }
        }

        return '';
    }

    /** Junta os trechos <t>, sem a transcrição fonética (<rPh>). */
    private function texto(DOMElement $no): string
    {
        $texto = '';
        foreach ($no->getElementsByTagNameNS('*', 't') as $t) {
            if ($t->parentNode?->localName !== 'rPh') {
                $texto .= $t->textContent;
            }
        }

        return $texto;
    }

    private function xml(string $parte): ?DOMDocument
    {
        $conteudo = $this->zip->getFromName($parte, self::MAX_BYTES_POR_PARTE + 1);
        if ($conteudo === false) {
            return null;
        }
        if (strlen($conteudo) > self::MAX_BYTES_POR_PARTE) {
            throw new RegraNegocioException('A planilha é grande demais para ser importada.');
        }

        $anterior = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if ($conteudo === '' || ! $dom->loadXML($conteudo, LIBXML_NONET) || $dom->doctype !== null) {
                throw $this->invalida();
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }
    }

    private function limpar(string $texto): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x00-\x1F]+/u', ' ', $texto));
    }

    private function invalida(): RegraNegocioException
    {
        return new RegraNegocioException('Não consegui ler o arquivo. Confira se é uma planilha .xlsx válida, sem senha.');
    }
}
