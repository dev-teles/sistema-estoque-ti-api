# Baixa por clínica — Plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** toda baixa de estoque por uso/entrega ou transferência fica ligada a uma clínica cadastrada ou à Sede, com filtro no Histórico e consumo por clínica no Fechamento Mensal.

**Architecture:** nova tabela `clinicas` (com a linha da Sede marcada por `sede = true`) e coluna `clinica_id` em `movimentacoes` e `reservas`. O `LedgerService` continua sendo o único ponto que grava saídas e passa a exigir a clínica, exceto em `dano`. No web, o seletor de clínica entra no modal de Saída e no formulário de Reserva, com um modal "Clínicas" para gestão.

**Tech Stack:** Laravel 12 / PHP 8.4 (testes em SQLite em memória, `php artisan test`), React 19 + TypeScript + TanStack Query, oxlint.

**Spec:** `api/docs/superpowers/specs/2026-12-22-baixa-por-clinica-design.md`

## Global Constraints

- Nome da linha inicial: `Sede (prédio)`, com `sede = true`. A Sede não pode ser desativada.
- Clínica: `nome` 150 único, `endereco` 255 opcional, `ativa` bool padrão true, `sede` bool padrão false. Sem rota DELETE.
- `clinica_id` é obrigatório na saída, exceto quando `motivo = dano`. Precisa existir e estar ativa.
- Escrita em clínicas: só admin e gestor (Model `rlsRequireRole` + triggers MySQL dentro de try/catch, como em `categorias`).
- Ordem das listas: Sede primeiro, depois por nome.
- Rótulo na tela: "Clínica / Local". Baixa sem clínica aparece como "Não informada".
- Relatório por clínica: quantidades, só de saídas `consumo` e `transferencia`, sem as estornadas.
- Mensagens: `Escolha a clínica ou a Sede.` (validação), `Clínica inexistente ou desativada.` (exists), `Informe a clínica ou a Sede para dar baixa.` (serviço), `Informe a clínica para confirmar a entrega.` (confirmação), `A Sede não pode ser desativada.`
- Repositórios `api/` e `web/` estão em `main`: commit só se o usuário pedir.

## Review Focus

1. Reserva cuja clínica foi desativada depois de criada: a confirmação continua funcionando com a clínica da reserva. Teste na Task 2.
2. Clínica desativada enquanto o modal de Saída está aberto: o servidor responde 422 com "Clínica inexistente ou desativada.". Teste na Task 2.
3. Baixas antigas sem clínica: aparecem como "Não informada" no relatório e no Histórico. Teste na Task 3. A tela é verificada na Task 6.
4. Webhook do Auvo continua criando a reserva sem clínica: o `AuvoTest` atual tem que seguir passando, e a Task 2 testa a confirmação dela.
5. Clique duplo em "Confirmar" no modal de clínica: usar o mesmo padrão `qc.isMutating` das outras telas. Verificação na Task 5.

---

### Task 1: Cadastro de clínicas (API)

**Files:**
- Create: `api/database/migrations/2026_12_22_000001_create_clinicas_table.php`
- Create: `api/app/Models/Clinica.php`
- Create: `api/app/Http/Controllers/ClinicaController.php`
- Modify: `api/routes/api.php`, `api/app/Http/Controllers/Controller.php`
- Test: `api/tests/Feature/ClinicaTest.php`

**Interfaces:**
- Produces: `App\Models\Clinica` (`$fillable = ['nome','endereco','ativa']`, casts `ativa`/`sede` bool, `const SEDE_NOME = 'Sede (prédio)'`, `scopeAtivas()`, `scopeOrdenadas()` = `orderByDesc('sede')->orderBy('nome')`). `Controller::clinicaAtiva(): Exists` = `Rule::exists('clinicas','id')->where('ativa', true)`.
- Rotas: `GET /clinicas` (todos; `?todas=1` inclui inativas), `POST /clinicas` e `PUT /clinicas/{clinica}` (`role:admin,gestor`). Resposta `{ data: Clinica | Clinica[] }` com `id, nome, endereco, ativa, sede`.

- [ ] **Step 1: Testes que falham** em `ClinicaTest`:
  - `test_sede_ja_vem_cadastrada_e_aparece_primeiro`: cria "Alfa Clínica", `GET /api/clinicas` → `data.0.nome === 'Sede (prédio)'`, `data.0.sede === true`, `data.1.nome === 'Alfa Clínica'`.
  - `test_operador_lista_mas_nao_cadastra_clinica`: operador `GET` → 200, `POST {nome:'X'}` → 403.
  - `test_gestor_cadastra_renomeia_e_desativa_clinica`: `POST` → 201. `PUT {nome:'Clínica Centro', ativa:false}` → 200. `GET` padrão não traz a clínica, `GET ?todas=1` traz. `POST` com nome repetido → 422 `errors.nome`.
  - `test_sede_nao_pode_ser_desativada`: `PUT /clinicas/{sede} {ativa:false}` → 422, message `A Sede não pode ser desativada.`
- [ ] **Step 2:** `php artisan test --filter=ClinicaTest`. Esperado: FAIL (rota não existe).
- [ ] **Step 3:** migration que cria a tabela, insere a Sede (`DB::table`, com timestamps) e, em MySQL/MariaDB, cria `rls_clinicas_before_insert`/`_before_update` (o operador recebe SIGNAL) dentro de try/catch. O `down` derruba os triggers e a tabela. Model com `HasRowLevelSecurity` e `rlsRequireRole('admin','gestor')` em creating/updating/deleting. Controller: `index`, `store` e `update`, com validação `nome` required string min:2 max:150 unique, `endereco` nullable max:255, `ativa` boolean, seguindo o padrão do `CategoriaController`.
- [ ] **Step 4:** `php artisan test --filter=ClinicaTest`. Esperado: PASS.

### Task 2: Clínica na saída, na reserva, na confirmação e no estorno (API)

**Files:**
- Create: `api/database/migrations/2026_12_22_000002_add_clinica_id_to_movimentacoes_and_reservas.php`
- Modify: `api/app/Services/LedgerService.php`, `api/app/Models/Movimentacao.php`, `api/app/Models/Reserva.php`, `api/app/Http/Controllers/EstoqueController.php`, `api/app/Http/Controllers/ReservaController.php`, `api/app/Http/Resources/MovimentacaoResource.php`, `api/app/Http/Resources/ReservaResource.php`, `api/lang/pt_BR/validation.php`
- Modify (testes existentes que fazem saída/reserva sem clínica): `api/tests/Feature/EstoqueTest.php` (linhas ~88, 104, 115-126, 185, 200, 266, 316, 437), `api/tests/Feature/RobustezTest.php` (linhas ~139, 150 ficam sem clínica na reserva; ~266 passa a esperar a mensagem de clínica)
- Test: `api/tests/Feature/ClinicaTest.php`

**Interfaces:**
- Consumes: `Clinica`, `Controller::clinicaAtiva()` (Task 1).
- Produces:
  - `movimentacoes.clinica_id` e `reservas.clinica_id`: FK opcional para `clinicas`, restrict on delete. Índice `(clinica_id, created_at)` em movimentacoes.
  - `Movimentacao::clinica(): BelongsTo`, `Reserva::clinica(): BelongsTo`.
  - `LedgerService::saida(Item, int, string $motivo, array $extra = [])`: lê `$extra['clinica_id']`. Se o motivo não for `dano` e não houver clínica, lança `RegraNegocioException('Informe a clínica ou a Sede para dar baixa.', 422)`.
  - `LedgerService::reservar(Item, int, string $solicitante, ?string $observacao = null, ?int $auvoTaskId = null, ?int $clinicaId = null): Reserva`.
  - `LedgerService::confirmarReserva(Reserva, ?int $clinicaId = null): Reserva`: usa `$clinicaId ?? $reserva->clinica_id`. Se nenhum existir, lança `RegraNegocioException('Informe a clínica para confirmar a entrega.', 422)` antes de qualquer lançamento. Grava a clínica usada na saída e na reserva.
  - `estornarMovimentacao` copia `clinica_id` da original.
  - Resources: `'clinica' => whenLoaded('clinica', fn () => $this->clinica ? ['id','nome'] : null)`, mais `clinica_id`. Os controllers carregam `clinica` junto com `item`/`user`.
  - Validação na saída: `clinica_id` → `['nullable','required_unless:motivo,dano','integer', clinicaAtiva()]`. `destino` perde o `required_if:motivo,transferencia`. Mensagens personalizadas: `clinica_id.required_unless` = `Escolha a clínica ou a Sede.`, `clinica_id.exists` = `Clínica inexistente ou desativada.`
  - `POST /reservas`: `clinica_id` → `['required','integer', clinicaAtiva()]`, com as mesmas mensagens.
  - `POST /reservas/{id}/confirmar`: `clinica_id` → `['nullable','integer', clinicaAtiva()]`.
  - `lang/pt_BR/validation.php` → `attributes.clinica_id = 'clínica'`.

- [ ] **Step 1: Testes que falham** em `ClinicaTest` (entrada de 10 unidades em `setUp`, operador logado):
  - `test_saida_por_uso_exige_clinica_ativa`: sem clínica → 422 `errors.clinica_id.0 === 'Escolha a clínica ou a Sede.'`. Com clínica inativa → 422 `errors.clinica_id.0 === 'Clínica inexistente ou desativada.'`. Com a Sede → 201 e `data.clinica.nome === 'Sede (prédio)'`.
  - `test_saida_por_dano_dispensa_clinica`: `motivo dano` + justificativa, sem clínica → 201 e `data.clinica === null`.
  - `test_transferencia_com_clinica_dispensa_setor_e_pessoa`: `motivo transferencia` + `clinica_id`, sem destino → 201.
  - `test_servico_recusa_saida_sem_clinica`: `app(LedgerService::class)->saida($item, 1, 'consumo')` lança `RegraNegocioException` com a mensagem do serviço. O saldo continua 10.
  - `test_reserva_da_tela_exige_clinica_e_a_baixa_herda`: `POST /reservas` sem clínica → 422. Com clínica → 201 e `data.clinica.id`. Confirmar sem body → 200 e a `Movimentacao` de saída tem esse `clinica_id`.
  - `test_reserva_sem_clinica_pede_clinica_na_confirmacao`: `reservar($item, 2, 'Ana')` direto no serviço (caso Auvo). Confirmar sem body → 422 com `Informe a clínica para confirmar a entrega.`, e a reserva continua `reservado`. Confirmar com `clinica_id` → 200, `data.clinica.id` igual ao enviado e a saída com o mesmo `clinica_id`.
  - `test_reserva_com_clinica_desativada_depois_ainda_confirma` (Review Focus 1).
  - `test_estorno_herda_a_clinica_da_saida`: gestor estorna uma saída com clínica, e a linha de estorno tem o mesmo `clinica_id`.
- [ ] **Step 2:** `php artisan test --filter=ClinicaTest`. Esperado: FAIL.
- [ ] **Step 3:** implementar as interfaces acima.
- [ ] **Step 4:** acrescentar `clinica_id` (Sede) aos testes antigos listados em Files. Em `RobustezTest::test_mensagens_da_api_saem_em_portugues`, a saída por transferência sem clínica passa a esperar `message === 'Escolha a clínica ou a Sede.'`.
- [ ] **Step 5:** `php artisan test`. Esperado: tudo PASS, inclusive o `AuvoTest`.

### Task 3: Histórico e Fechamento Mensal por clínica (API)

**Files:**
- Modify: `api/app/Http/Controllers/MovimentacaoController.php`, `api/app/Http/Controllers/RelatorioController.php`, `api/docs/api.md`
- Test: `api/tests/Feature/ClinicaTest.php`

**Interfaces:**
- Consumes: `movimentacoes.clinica_id`, `Movimentacao::clinica()` (Task 2).
- Produces:
  - `GET /movimentacoes?clinica_id=` (integer min:1), com `clinica` carregada em cada linha.
  - `GET /relatorios/mensal` → `data.por_clinica: Array<{ clinica_id: int|null, clinica: string, item_id: int, item: string, unidade_medida: string, quantidade: int }>`. Quando `clinica_id` é null, `clinica` vale `'Não informada'`. Ordem: Sede, depois as outras clínicas por nome, "Não informada" por último. Dentro de cada clínica, por nome do item. Agrega `SUM(-delta_fisico)` de `tipo = saida`, `motivo IN (consumo, transferencia)`, `whereDoesntHave('estornos')`, no mês (mesmos limites UTC do relatório atual).

- [ ] **Step 1: Testes que falham:**
  - `test_historico_filtra_por_clinica`: saídas para a Sede e para a "Clínica Norte". `GET /movimentacoes?clinica_id={norte}` → `meta.total === 1`, `data.0.clinica.nome === 'Clínica Norte'`.
  - `test_fechamento_mensal_traz_consumo_por_clinica`: Sede 3 + 2 (mesmo item → 5), Norte 4, uma saída de 1 para a Norte estornada (fica fora), uma saída de dano (fica fora) e uma saída antiga gravada com `Movimentacao::forceCreate` com `clinica_id` null (`motivo consumo`, quantidade 1, deltas e saldos coerentes). Esperado: `por_clinica` = `[Sede 5, Clínica Norte 4, Não informada 1]` nessa ordem.
- [ ] **Step 2:** `php artisan test --filter=ClinicaTest`. Esperado: FAIL.
- [ ] **Step 3:** implementar. Em `docs/api.md`, criar a seção Clínicas e atualizar `/estoque/saida`, `/reservas`, `/reservas/{id}/confirmar`, `/movimentacoes` e `/relatorios/mensal`.
- [ ] **Step 4:** `php artisan test` e `vendor/bin/pint --test`. Esperado: PASS e nenhum arquivo para formatar.

### Task 4: Clínicas e Saída na tela de Estoque (web)

**Files:**
- Create: `web/src/features/clinicas/ClinicasModal.tsx`, `web/src/features/clinicas/SeletorClinica.tsx`, `web/src/hooks/useClinicas.ts`
- Modify: `web/src/types/estoque.ts`, `web/src/features/estoque/EstoqueView.tsx`

**Interfaces:**
- Produces:
  - `interface Clinica { id: number; nome: string; endereco?: string | null; ativa: boolean; sede: boolean }`. Em `Movimentacao` e `Reserva`: `clinica?: { id: number; nome: string } | null`.
  - `useClinicas(todas = false)`: `useQuery` com chave `['clinicas', todas]` → `Clinica[]` de `GET /clinicas`.
  - `<SeletorClinica value={string} onChange={(id: string) => void} obrigatorio={boolean} id={string} />`: `<select>` nativo com as clínicas ativas (a ordem já vem da API) e a opção vazia "Selecione…". Rótulo "Clínica / Local", com `*` quando obrigatório.
  - `<ClinicasModal onClose={() => void} />`: lista (`useClinicas(true)`), formulário para adicionar (nome, endereço), edição inline do nome e endereço, botão Ativar/Desativar (oculto na Sede). Depois de salvar, invalida `['clinicas']`. Erros com `mensagemDeErro`.
- [ ] **Step 1:** botão "Clínicas" ao lado do botão de itens inativos (`podeGerir`), abrindo o `ClinicasModal`.
- [ ] **Step 2:** no modal de Saída, `SeletorClinica` acima do bloco Setor/Pessoa, obrigatório quando `motivo !== 'dano'`. Envia `clinica_id: Number(...) || undefined`. Remove a exigência local de Setor/Pessoa na transferência e o `*` dos rótulos. Zera a clínica em `abrirModalMovimento` e no `onSuccess`.
- [ ] **Step 3:** `npm run lint` e `npx tsc -b`. Esperado: sem erros.

### Task 5: Clínica nas Reservas (web)

**Files:**
- Modify: `web/src/features/reservas/ReservasView.tsx`

**Interfaces:**
- Consumes: `SeletorClinica`, `useClinicas`, tipo `Reserva.clinica` (Task 4).
- [ ] **Step 1:** formulário Nova Reserva com `SeletorClinica` obrigatório. Envia `clinica_id`.
- [ ] **Step 2:** na lista de pendentes, mostrar `r.clinica?.nome ?? 'Sem clínica'` junto do solicitante. "Confirmar": se a reserva tem clínica, faz o POST direto, como hoje. Se não tem, abre um modal com `SeletorClinica` e confirma com `{ clinica_id }`. O botão do modal usa `mutationKey: ['acao-reserva']` + `qc.isMutating` contra clique duplo.
- [ ] **Step 3:** `npm run lint` e `npx tsc -b`. Esperado: sem erros.

### Task 6: Histórico e planilha "Por clínica" (web)

**Files:**
- Modify: `web/src/features/relatorios/HistoricoView.tsx`, `web/src/utils/relatoriosExcel.ts`

**Interfaces:**
- Consumes: `useClinicas(true)`, `Movimentacao.clinica`, `por_clinica` (Task 3).
- Produces: `baixarPlanilhaXlsx(nomeArquivo: string, spec: ExcelSheetSpec | ExcelSheetSpec[])`, que gera `sheet1..N` no workbook, nos rels e no content-types. As chamadas atuais seguem funcionando com um spec só.
- [ ] **Step 1:** coluna "Clínica" no Histórico: `m.clinica?.nome` ou, para `tipo === 'saida'` sem clínica, "Não informada". Para os outros tipos, "—". Select de filtro "Todas as clínicas" + lista (inclui inativas), que manda `clinica_id` na query, entra na `queryKey` e volta para a página 1.
- [ ] **Step 2:** `exportarPlanilhaFechamentoMensal` recebe `por_clinica` e acrescenta a aba "Por clínica", com título, colunas Clínica / Item / Un. / Quantidade, um subtotal por clínica e o total geral, usando os estilos existentes (`header`, `text`, `totalLabel`, `totalInt`).
- [ ] **Step 3:** `npm run lint` e `npm run build`. Esperado: sem erros.

### Task 7: Verificação final

- [ ] `cd api && php artisan test`: todos passam.
- [ ] `cd api && vendor/bin/pint --test`: limpo.
- [ ] `cd web && npm run lint && npm run build`: sem erros.
- [ ] Abrir o app localmente e conferir: modal de Saída exige clínica, reserva sem clínica pede clínica ao confirmar, Histórico filtra, planilha do fechamento tem a aba "Por clínica".
