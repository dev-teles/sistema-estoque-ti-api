# API · Estoque de TI

Referência de todas as rotas, definidas em [`routes/api.php`](../routes/api.php).

- **Base:** `/api`
- **Formato:** JSON. A importação de equipamentos é a exceção e recebe `multipart/form-data`.
- **Datas:** ISO 8601 em UTC. Filtros por dia ou mês usam o horário de São Paulo.
- **Perfis:** `gestor` (Operador de TI) e `admin`. O antigo perfil `operador` não existe mais. Nas tabelas, "todos" significa qualquer usuário logado.

## Autenticação

O `POST /auth/login` devolve um token JWT válido por 8 horas e também o grava no cookie `estoque_ti_jwt` (`HttpOnly`). No navegador, o cookie basta. Em outros clientes, envie:

```
Authorization: Bearer <token>
```

Se a requisição tiver os dois, vale o cookie.

## Erros

| Status | Quando | Corpo |
| --- | --- | --- |
| `401` | Sem login, token vencido ou sessão encerrada | `{ "message": "Sessão encerrada ou inexistente. Entre novamente." }` |
| `403` | Perfil sem permissão, robô bloqueado ou acesso sem HTTPS em produção | `{ "message": "..." }` |
| `404` | Registro ou rota não existe | `{ "message": "Registro não encontrado." }` ou `{ "message": "Rota não encontrada." }` |
| `405` | Método não aceito pela rota | `{ "message": "Método não permitido nesta rota." }` |
| `409` | Equipamento da planilha cadastrado por outra pessoa durante a importação | `{ "message": "..." }` |
| `422` | Validação | `{ "message": "...", "errors": { "campo": ["..."] } }` |
| `422` | Regra de negócio, como saldo insuficiente | `{ "message": "...", "detalhes": { ... } }`. `detalhes` é opcional |
| `423` | Categoria em auditoria | `{ "message": "..." }` |
| `429` | Limite de requisições | `{ "message": "Muitas requisições. Aguarde alguns instantes antes de tentar novamente." }` |
| `503` | Auvo não configurado em produção | `{ "message": "..." }` |

As mensagens saem em português. Com mais de um campo inválido, `message` traz o primeiro erro e a quantidade dos demais: `O campo nome é obrigatório. (e mais 2 erros)`.

## Limites

| O quê | Limite |
| --- | --- |
| Login | Por minuto: 5 por IP e e-mail, 10 por conta e 15 por IP |
| Rotas com login | 120 por minuto por usuário |
| Webhook do Auvo | 20 por minuto por IP |
| Corpo da requisição | 512 KB |
| Planilha de equipamentos | 2 MB |

Tags HTML e scripts são removidos dos textos recebidos, exceto das senhas. Os campos `website` e `_hp` são armadilhas para robôs: não os preencha.

## Paginação

Listas paginadas aceitam `page` e `per_page` (padrão 15, máximo 100) e devolvem `data` e `meta`, com `current_page`, `last_page`, `per_page` e `total`. O padrão é outro em movimentações e registro de acessos (25) e em equipamentos (50).

## Conta

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `POST` | `/auth/login` | público | `{ email, password }` |
| `GET` | `/auth/me` | todos | Usuário logado |
| `POST` | `/auth/change-password` | todos | `{ current_password, password }`, mínimo de 8 caracteres. Encerra as outras sessões e grava um novo cookie |
| `POST` | `/auth/logout` | todos | Encerra a sessão atual |

Resposta do login:

```json
{
  "token": "eyJ...",
  "token_type": "Bearer",
  "expires_in": 28800,
  "user": {
    "id": 1,
    "name": "Ana Souza",
    "email": "ana@exemplo.com",
    "role": "gestor",
    "role_label": "Operador de TI",
    "ativo": true,
    "ultimo_login_em": "2026-12-22T12:00:00+00:00",
    "created_at": "2026-11-05T12:00:00+00:00"
  }
}
```

E-mail ou senha errados e conta inativa devolvem `422` em `errors.email`.

## Usuários e acessos

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/usuarios?search=` | admin | Lista paginada |
| `POST` | `/usuarios` | admin | `{ name, email, password, role }`. Responde `201` |
| `PUT` | `/usuarios/{id}` | admin | `name`, `email`, `password`, `role` e `ativo`, todos opcionais |
| `GET` | `/logs-acesso?evento=` | admin | Lista paginada. `evento`: `login`, `login_falhou`, `logout` ou `acesso_negado` |

Desativar uma conta ou trocar a senha dela encerra as sessões. Ao trocar a própria senha, a resposta grava um novo cookie, e só a sessão atual continua. Ninguém desativa nem rebaixa a própria conta (`422`).

## Início

`GET /dashboard` (todos) devolve em `data`:

- `kpis`: `total_itens`, `itens_regulares`, `itens_alerta`, `itens_criticos`, `reservas_pendentes` e `auditorias_em_andamento`;
- `reservas_pendentes`: as 50 mais antigas;
- `ultimas_movimentacoes`: as 25 mais recentes.

## Categorias

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/categorias` | todos | Lista completa, com `itens_count` |
| `POST` | `/categorias` | todos | `{ nome, descricao }`. Nome único. Responde `201` |
| `PUT` | `/categorias/{id}` | todos | Mesmos campos |

## Clínicas

A clínica (ou a Sede) é o destino das baixas. A Sede vem cadastrada (`sede: true`), aparece primeiro e não pode ser desativada. Clínicas não são excluídas: o histórico aponta para elas.

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/clinicas` | todos | Só as ativas, Sede primeiro e depois por nome. `todas=1` inclui as desativadas |
| `POST` | `/clinicas` | todos | `{ nome, endereco, ativa }`. Nome único, até 150 caracteres. Responde `201` |
| `PUT` | `/clinicas/{id}` | todos | Mesmos campos. Desativar a Sede dá `422` |

Cada clínica: `{ id, nome, endereco, ativa, sede }`.

## Itens

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/catalogo?search=&categoria_id=` | todos | Lista paginada. `incluir_inativos=1` ou `apenas_inativos=1` mostram os inativos |
| `GET` | `/catalogo/{id}` | todos | Detalhe, inclusive de item inativo |
| `POST` | `/catalogo` | todos | Cria. Responde `201` |
| `PUT` | `/catalogo/{id}` | todos | Edita |
| `DELETE` | `/catalogo/{id}` | todos | Inativa. Com reserva pendente dá `422` |
| `POST` | `/catalogo/{id}/restaurar` | todos | Reativa |

Campos de criar e editar:

| Campo | Regra |
| --- | --- |
| `nome` | Obrigatório ao criar, até 150 caracteres |
| `categoria_id` | Obrigatório ao criar |
| `quantidade_minima` | Obrigatório ao criar, de 0 a 1.000.000 |
| `numero_serie` | Opcional, 4 dígitos |
| `descricao` | Opcional, até 255 caracteres |
| `unidade_medida` | Opcional, até 20 caracteres. Padrão `un` |
| `lead_time_dias` | Opcional, prazo de reposição de 0 a 365 dias |

## Estoque

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/estoque?search=&categoria_id=&status=&sort=` | todos | Saldos, paginado. `status`: `regular`, `alerta` ou `critico`. `sort`: `nome`, `saldo` ou `status` |
| `POST` | `/estoque/entrada` | todos | `{ item_id, quantidade, nota_fiscal_id, valor_unitario, justificativa }`. Só os dois primeiros são obrigatórios |
| `POST` | `/estoque/saida` | todos | `{ item_id, quantidade, motivo, clinica_id, destino, justificativa }` |
| `POST` | `/estoque/estorno` | todos | `{ movimentacao_id, justificativa }`, com justificativa de 10 a 500 caracteres |

Os três `POST` respondem `201` com a movimentação criada.

Na saída, `motivo` é obrigatório:

| `motivo` | Exige também |
| --- | --- |
| `consumo` | `clinica_id` |
| `transferencia` | `clinica_id` |
| `dano` | `justificativa` (`clinica_id` opcional) |

`clinica_id` precisa ser de uma clínica ativa. `destino` (setor/pessoa) é sempre opcional, mas setor do prédio (`"Setor: ..."`) só vale para a Sede: numa clínica responde `422` em `destino`. O mesmo vale para o `solicitante` da reserva.

Saída maior que o saldo disponível:

```json
{
  "message": "Saldo insuficiente para \"Mouse USB óptico\". Disponível: 9, físico: 9.",
  "detalhes": { "saldo_fisico": 9, "saldo_disponivel": 9 }
}
```

O estorno desfaz uma entrada ou saída inteira, uma única vez, e herda a clínica da original.

## Movimentações

`GET /movimentacoes` (todos): histórico paginado, do mais recente para o mais antigo. Somente leitura.

Filtros: `item_id`, `user_id`, `reserva_id`, `nota_fiscal_id`, `auditoria_id`, `clinica_id`, `tipo`, `data_inicio` e `data_fim` (`AAAA-MM-DD`).

| `tipo` | Efeito |
| --- | --- |
| `entrada` | Aumenta o saldo físico |
| `saida` | Reduz o saldo físico. Na entrega de uma reserva, reduz também o reservado |
| `reserva` | Aumenta o reservado |
| `cancelamento_reserva` | Reduz o reservado |
| `estorno` | Reverte uma entrada ou saída |
| `ajuste_auditoria` | Acerta o saldo físico ao fim de uma auditoria |

Exemplo:

```json
{
  "id": 2,
  "tipo": "saida",
  "motivo": "consumo",
  "quantidade": 1,
  "delta_fisico": -1,
  "delta_reservado": 0,
  "saldo_fisico_apos": 9,
  "saldo_reservado_apos": 0,
  "valor_unitario": null,
  "item": { "id": 1, "nome": "Mouse USB óptico", "unidade_medida": "un" },
  "user": { "id": 1, "name": "Ana Souza" },
  "nota_fiscal": null,
  "clinica_id": 1,
  "clinica": { "id": 1, "nome": "Sede Grupo RioMais" },
  "reserva_id": null,
  "auditoria_id": null,
  "movimentacao_estornada_id": null,
  "estornada": false,
  "destino": null,
  "justificativa": null,
  "created_at": "2026-12-22T12:00:00+00:00"
}
```

## Reservas

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/reservas?status=&search=` | todos | Lista paginada. `status`: `reservado` (padrão), `entregue`, `cancelado` ou `todas` |
| `POST` | `/reservas` | todos | `{ item_id, quantidade, solicitante, clinica_id, observacao }`. Observação opcional. Responde `201` |
| `PUT` | `/reservas/{id}` | todos | Mesmos campos do `POST`. Só enquanto aguarda retirada (senão `422`). Trocar item ou quantidade lança reserva ou cancelamento de reserva no histórico |
| `POST` | `/reservas/{id}/confirmar` | todos | `{ clinica_id }`, opcional. Entrega e dá baixa no saldo físico |
| `POST` | `/reservas/{id}/cancelar` | todos | `{ justificativa }`, opcional. Libera a quantidade reservada |

Reserva já entregue ou cancelada não muda mais (`422`).

A baixa da entrega vai para o `clinica_id` enviado ou, sem ele, para a clínica da reserva. Reservas criadas pelo webhook do Auvo não têm clínica: confirmar sem `clinica_id` dá `422` ("Informe a clínica para confirmar a entrega.").

## Equipamentos

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/equipamentos?search=&tipo=&setor=&clinica_id=&status=&sem_responsavel=1` | todos | Lista paginada, com o local em `clinica`. Traz também `setores`, com todos os setores em uso. A busca também procura pelo nome da clínica |
| `POST` | `/equipamentos` | todos | Cria. Responde `201` |
| `PUT` | `/equipamentos/{id}` | todos | Edita. Envie todos os campos obrigatórios |
| `DELETE` | `/equipamentos/{id}` | todos | Exclui em definitivo |
| `POST` | `/equipamentos/importar/previa` | todos | Lê a planilha sem gravar |
| `POST` | `/equipamentos/importar` | todos | Grava os equipamentos novos |

Campos:

| Campo | Regra |
| --- | --- |
| `tipo` | Obrigatório: `notebook`, `impressora` ou `outro` |
| `modelo` | Obrigatório, até 150 caracteres |
| `patrimonio` | Obrigatório, 4 dígitos, único |
| `clinica_id` | Obrigatório: a Sede ou uma clínica ativa. Quem já está numa clínica desativada pode continuar nela |
| `setor` | Até 100 caracteres. Obrigatório na Sede; numa clínica fica vazio (`Setor do prédio só vale para a Sede.`) |
| `status` | Obrigatório: `em_uso`, `disponivel`, `manutencao` ou `baixado` |
| `pessoa` | Opcional, até 150 caracteres. Numa clínica, é a supervisora |
| `numero_serie` | Opcional, até 100 caracteres |
| `observacao` | Opcional, até 500 caracteres |
| `item_id` | Opcional, item do catálogo relacionado |

`sem_responsavel=1` traz os equipamentos em uso e sem pessoa (ou supervisora) que são notebooks ou estão em "Sem setor".

### Importação

As duas rotas recebem o arquivo `.xlsx` no campo `arquivo`. A prévia responde:

```json
{
  "data": {
    "encontrados": 2,
    "novos": [
      { "local": "linha 2", "patrimonio": "2136", "modelo": "Notebook Dell", "tipo": "notebook", "setor": "Financeiro", "pessoa": "Ana", "observacao": null }
    ],
    "ignorados": [
      { "local": "linha 3", "patrimonio": "2136", "modelo": "Notebook Dell", "tipo": "notebook", "setor": "RH", "pessoa": null, "observacao": null, "motivo": "Patrimônio repetido na planilha (linha 2)" }
    ],
    "avisos": []
  }
}
```

A importação responde `{ "data": { "importados": 1, "ignorados": 1 } }`. As regras de leitura estão no [README](../README.md#importação-de-equipamentos).

## Relatórios

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/relatorios/mensal?mes=AAAA-MM` | todos | Fechamento do mês. Sem `mes`, usa o atual |
| `GET` | `/relatorios/criticos` | todos | Itens que precisam de compra |

O fechamento traz `mes`, `periodo`, `totais`, `itens` e `por_clinica`. Cada item tem `saldo_inicial`, `entradas`, `consumo`, `baixas_dano`, `ajustes`, `saldo_final` e `valor_entradas`.

`por_clinica` lista a quantidade baixada no mês por clínica e item: `{ clinica_id, clinica, item_id, item, unidade_medida, quantidade }`. Conta saídas por uso e transferência, sem as estornadas. Baixas anteriores às clínicas aparecem como `"Não informada"` (`clinica_id: null`), por último. Quantidades, não valores: as saídas não guardam preço.

Nos itens para compra, com base nas saídas dos últimos 30 dias:

- `ponto_pedido` = quantidade mínima + consumo médio diário × prazo de reposição, com o consumo arredondado para cima;
- `sugestao_compra` = o dobro do ponto de pedido menos o saldo disponível;
- entram na lista os itens com saldo disponível igual ou abaixo do ponto de pedido.

## Auvo

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/auvo/tarefas/{id}` | todos | Busca o chamado e, se não achar, a tarefa. Devolve `task_id`, `solicitante`, `orientacao`, `tecnico`, `data_tarefa` e `modo_demo` |
| `POST` | `/webhooks/auvo` | segredo | Cria uma reserva a partir de uma tarefa |

`modo_demo: true` indica dados fictícios, usados no ambiente local sem credenciais do Auvo.

O webhook exige o cabeçalho `X-Auvo-Token` igual a `AUVO_WEBHOOK_SECRET`, ou um usuário logado:

```json
{ "taskID": 123, "item_id": 1, "quantidade": 1, "customerDescription": "Financeiro", "orientation": "Trocar mouse" }
```

`taskID` e `item_id` são obrigatórios. Responde `201` com `reserva_id`. Se a mesma tarefa chegar de novo para o mesmo item, responde `200` com a reserva já criada.

## Rotas sem tela

Funcionam na API, mas a interface ainda não as usa.

### Fornecedores

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/fornecedores?search=` | todos | Lista completa. Busca por nome ou CNPJ |
| `POST` | `/fornecedores` | todos | `{ nome, cnpj, contato_nome, email, telefone }`. Nome e CNPJ obrigatórios. Responde `201` |
| `PUT` | `/fornecedores/{id}` | todos | Mesmos campos |

O CNPJ é único, pode vir com pontuação e é guardado só com os 14 dígitos.

### Notas fiscais

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/notas-fiscais?search=&fornecedor_id=` | todos | Lista paginada. Busca pelo número |
| `GET` | `/notas-fiscais/{id}` | todos | Detalhe com as entradas |
| `POST` | `/notas-fiscais` | todos | Registra a nota e, se houver `itens`, dá entrada em todos. Responde `201` |

```json
{
  "fornecedor_id": 1,
  "numero": "12345",
  "serie": "1",
  "data_emissao": "2026-12-20",
  "valor_total": 500.0,
  "itens": [{ "item_id": 1, "quantidade": 10, "valor_unitario": 50.0 }]
}
```

`fornecedor_id`, `numero` e `data_emissao` são obrigatórios. Aceita também `observacao` e até 200 itens. Número e série não se repetem para o mesmo fornecedor.

### Auditorias de inventário

| Método | Rota | Perfil | Descrição |
| --- | --- | --- | --- |
| `GET` | `/auditorias?status=` | todos | Lista paginada. `status`: `em_andamento` ou `finalizada` |
| `GET` | `/auditorias/{id}` | todos | Itens a contar. O saldo do sistema só aparece depois de finalizada |
| `POST` | `/auditorias/iniciar` | todos | `{ categoria_id, observacao }`. Uma por categoria. Responde `201` |
| `POST` | `/auditorias/{id}/contagem` | todos | `{ "contagens": [{ "item_id": 1, "quantidade_contada": 8 }] }`. Pode ser reenviada |
| `GET` | `/auditorias/{id}/reconciliacao` | todos | Diferenças antes de finalizar |
| `POST` | `/auditorias/{id}/finalizar` | todos | Gera os ajustes e libera a categoria |

Durante a auditoria, saídas, reservas, entregas e estornos da categoria respondem `423`. Entradas continuam liberadas e não viram diferença na contagem.
