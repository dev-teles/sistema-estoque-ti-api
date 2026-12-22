# Importação de planilha na aba "Equipamentos"

**Objetivo:** levar para a aba Equipamentos a planilha que a equipe já mantém, sem redigitar.

## Abordagens
- **Importar para a tabela `equipamentos` existente (escolhida):** um registro por patrimônio, fora do saldo de estoque.
- Itens do catálogo: permitiria "retirar" um notebook que já está com alguém, ou o mostraria como "Em falta".

## Regras da importação (.xlsx, até 2 MB e 2000 equipamentos; admin e gestor)
- Procura o cabeçalho Setor / Patrimônio / Equipamento em cada aba visível. Conteúdo fora dessas colunas não é importado, mas gera aviso.
- A prévia não grava nada. A confirmação reenvia o arquivo, que é lido e validado de novo no servidor.
- Patrimônio com menos de 4 dígitos recebe zeros à esquerda (702 vira 0702), pois o cadastro exige 4 e o Excel os descarta.
- Setor e pessoa vêm juntos na planilha ("FINANCEIRO BIANCA") e são separados: setor já cadastrado ou da lista padrão; texto que aparece sozinho em outra linha; ou começo comum a textos diferentes. O que não se encaixa entra como pessoa em "Sem setor", com aviso.
- `?` e `-` contam como vazio. Comentários das células viram observação.
- Tipo pelo nome: notebook, impressora ou outro. Status inicial: em uso.
- Patrimônio já cadastrado ou repetido é ignorado, com o motivo; registros existentes nunca são sobrescritos.
- Gravação em transação: ou entra tudo, ou nada.
- Leitor próprio (`PlanilhaXlsx`) sobre `ZipArchive`/DOM: evita uma dependência grande e lê comentários.

## API
`POST /api/equipamentos/importar/previa`, `POST /api/equipamentos/importar`
