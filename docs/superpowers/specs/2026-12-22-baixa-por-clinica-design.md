# Baixa de estoque associada a uma clínica (ou à Sede)

## Por que

A empresa atende os setores do prédio (a Sede) e várias clínicas médicas espalhadas pela cidade. Hoje a baixa de estoque grava o destino em texto livre ("Setor: Financeiro • Pessoa: Bianca"). Esse texto fica criptografado, por isso não dá para filtrar nem somar o consumo de cada local. O objetivo é saber quanto cada clínica (e a Sede) consome, para relatório e rateio.

## Decisões do usuário

- **Opção A:** toda baixa tem um local obrigatório, que é uma clínica ou a Sede (Sede Grupo RioMais). A Sede fica na mesma lista das clínicas.
- **Setor só na Sede:** baixa (ou reserva) para uma clínica não pode ter setor do prédio. Na tela, o campo Setor some ao escolher uma clínica. A API recusa `"Setor: ..."` em `destino`/`solicitante` quando a clínica não é a Sede. Nas clínicas (SupraMed) o vínculo é a supervisora, opcional, gravada como `"Supervisora: <nome>"`. Na reserva para clínica sem supervisora, o solicitante passa a ser o nome da clínica.

## Objetivos

- Toda saída de estoque por uso/entrega ou transferência fica ligada a um local cadastrado (clínica ou Sede). A regra vale nos dois caminhos de baixa: a Saída direta e a confirmação de reserva.
- O servidor recusa a baixa sem local. A tela não é a única barreira.
- O Histórico mostra e filtra por clínica. O Fechamento Mensal traz o consumo por clínica.

## Não-objetivos

- Preencher a clínica das baixas antigas. O livro-razão é imutável: elas aparecem como "Não informada".
- Mapear automaticamente o cliente do Auvo para uma clínica. Fica como evolução possível.
- Valor em R$ por clínica. As saídas não guardam valor unitário (só as entradas guardam), então o relatório traz **quantidades**. Custo por clínica exigiria uma regra de custeio (ex.: custo médio das entradas) e é outro trabalho.
- Mudar a lista de setores, que continua guardada no navegador de cada usuário.

## Anti-objetivos (seria um fracasso mesmo funcionando)

- Haver um caminho de baixa por uso/entrega que pule a clínica (por exemplo, a confirmação de reserva).
- Excluir uma clínica e quebrar o histórico: clínicas são desativadas, nunca apagadas.

## Abordagens

1. **Cadastro `clinicas` + coluna `clinica_id` (referência) nas movimentações e nas reservas. Escolhida.** É um campo de verdade, que dá para filtrar e somar em SQL, e o histórico continua íntegro (restrict on delete).
2. **Continuar no texto `destino` com o prefixo "Clínica: X".** Descartada: o campo é criptografado, não dá para agregar, e erros de digitação viram clínicas diferentes.
3. **Tabela genérica `locais` com tipo (clínica/sede).** Descartada: a Sede é uma linha só, e basta um campo `sede` (bool) para colocá-la no topo e impedir que seja desativada. O usuário fala em "clínica", então a tabela leva esse nome e a tela mostra "Clínica / Local".

## Como fica

### Cadastro de clínicas
- Tabela `clinicas`: `id`, `nome` (150, único), `endereco` (255, opcional, bairro ou endereço), `ativa` (bool, padrão true), `sede` (bool, padrão false), timestamps.
- A migration já insere **"Sede Grupo RioMais"** com `sede = true`, para existir também em produção. A linha marcada como sede vem primeiro nas listas e não pode ser desativada. Pode ser renomeada.
- `GET /api/clinicas`: qualquer usuário logado. Por padrão traz só as ativas; com `?todas=1` traz também as inativas (usado no modal de gestão). Ordem: Sede primeiro, depois por nome.
- `POST /api/clinicas` e `PUT /api/clinicas/{clinica}`: admin e gestor.
- Escrita só para admin e gestor, nos dois níveis do projeto: no Model (`rlsRequireRole`) e com triggers MySQL iguais às de `categorias`, dentro de try/catch.
- Não existe exclusão. Uma clínica desativada some das listas de escolha, mas continua no histórico e nos relatórios.
- **Na tela:** botão "Clínicas" na tela de Estoque, só para admin e gestor, ao lado do botão de itens inativos. Abre um modal com a lista para adicionar, renomear e ativar/desativar. A Sede vem sempre no topo.

### Saída (tela de Estoque)
- Novo campo **"Clínica / Local"**, acima de Setor/Pessoa. Lista só as ativas, com a Sede primeiro, e dá para buscar digitando.
- Obrigatório para **Uso / Entrega** e **Transferência**. Opcional para **Defeito / Descarte**.
- Na transferência, o local escolhido já é o destino. Setor e Pessoa passam a ser opcionais (hoje um dos dois é exigido).
- **API** `POST /api/estoque/saida`: novo `clinica_id`, `required_unless:motivo,dano`, que precisa existir e estar ativa.

### Reservas
- A reserva ganha `clinica_id` (pode ficar vazio).
- **Criada na tela de Reservas:** o campo Clínica / Local é obrigatório (`POST /api/reservas` exige `clinica_id`, ativa). O solicitante (Setor/Pessoa) continua obrigatório como hoje, porque diz quem pediu.
- **Criada pelo webhook do Auvo:** chega sem clínica.
- **Confirmação** (`POST /api/reservas/{id}/confirmar`): aceita `clinica_id`. A baixa usa o `clinica_id` enviado ou, se nenhum for enviado, o da reserva. Se nenhum dos dois existir, devolve 422 com a mensagem "Informe a clínica para confirmar a entrega". Na tela, ao confirmar uma reserva sem clínica, abre um pequeno modal para escolher. Com clínica, confirma direto, como hoje.
- A lista de reservas pendentes mostra a clínica de cada reserva.

### Estorno
- O lançamento de estorno copia o `clinica_id` da movimentação original. Assim o consumo por clínica fecha a conta.

### Livro-razão
- `movimentacoes.clinica_id`: referência opcional, restrict on delete, índice `(clinica_id, created_at)`. Acrescentar a coluna não altera linhas existentes, então os triggers que bloqueiam UPDATE e DELETE não são afetados.
- O `LedgerService` continua sendo o único ponto de gravação: `saida()` e `confirmarReserva()` recebem a clínica. A regra "obrigatório exceto dano" fica no serviço, para nenhum caminho escapar dela.
- `MovimentacaoResource` e `ReservaResource` devolvem `clinica: {id, nome} | null`.

### Histórico
- Nova coluna "Clínica" (vazia aparece como "Não informada" nas saídas antigas) e novo filtro por clínica, aplicado no servidor (`GET /api/movimentacoes?clinica_id=`).

### Fechamento Mensal
- `GET /api/relatorios/mensal` ganha `por_clinica`: linhas de clínica × item com a quantidade baixada no mês (uso/entrega e transferência). Saídas estornadas não contam, como já acontece na lista de compras. Baixas sem clínica entram em "Não informada".
- A planilha .xlsx do fechamento ganha a aba **"Por clínica"**.

## Fica a critério de quem implementa
- O componente de escolha da clínica (select nativo com digitação ou datalist ligado ao id).
- A forma da migration no SQLite dos testes (o Laravel 12 recria a tabela ao acrescentar uma chave estrangeira).
- Testes de feature: saída sem clínica recusada (exceto dano), clínica inativa recusada, reserva sem clínica exige clínica na confirmação, estorno herda a clínica, filtro do histórico, `por_clinica` do relatório, operador não cria clínica.
- Atualizar `docs/api.md`.

## Decisões minhas (para conferir)
1. Defeito / Descarte não exige clínica.
2. Só admin e gestor cadastram clínicas. O operador escolhe na lista. Se a clínica não estiver lá, ele precisa pedir a um gestor.
3. Na transferência, Setor/Pessoa deixam de ser obrigatórios, porque a clínica já é o destino.
4. O cadastro de clínicas fica num modal na tela de Estoque, e não numa aba nova.
5. Reserva criada na tela exige clínica. A do Auvo pede a clínica na confirmação.
