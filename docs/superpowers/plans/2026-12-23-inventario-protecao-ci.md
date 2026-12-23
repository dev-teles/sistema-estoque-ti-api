# Inventário, proteção contra tela branca e testes automáticos Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** tela de Inventário sobre `/auditorias`, sem fornecedores e notas fiscais; uma tela que quebra não deixa o sistema em branco; testes rodando no GitHub a cada envio.

**Architecture:**
- **Inventário:** `web/src/features/inventario/` (lista e detalhe), com os tipos em `types/estoque.ts`.
- **Proteção:** o componente de classe `LimiteDeErro` em `components/ui/`, em volta de cada aba e do sistema.
- **Testes automáticos:** um workflow por repositório em `.github/workflows/`.

**Tech Stack:** Laravel 12 (PHPUnit, Pint), React 19, TypeScript, TanStack Query, Tailwind 4, GitHub Actions. A interface não tem executor de testes: a verificação usa `npx tsc -b`, `npx oxlint`, `npm run build` e o navegador.

**Spec:** `api/docs/superpowers/specs/2026-12-23-inventario-protecao-ci-design.md`

## Global Constraints

- Nenhuma dependência nova.
- Nenhuma migração que apague tabelas ou dados.
- A contagem nunca mostra o saldo do sistema enquanto o inventário está em andamento. O saldo só aparece em "Conferir diferenças" e depois de finalizado.
- Visual das outras telas: cores `#0e1218`/`#1f2633`/`#d4a359`, `Aviso`, `LinhasCarregando`, `Paginacao` e janelas com `janela-fundo`.

## Review Focus

- **Categoria sem itens:** a contagem mostra que não há o que contar, e "Salvar contagem" fica desativado.
- **Campo de quantidade vazio:** não é enviado, porque contar zero é diferente de não contar. Também não vira 0.
- **Contagem alterada e não salva:** "Conferir diferenças" e "Finalizar" pedem para salvar antes.
- **Erro da API ao finalizar** (saldo abaixo do reservado): a mensagem aparece, o inventário continua aberto e a contagem não se perde.
- **Tela que quebra:** trocar de aba limpa o erro, e "Tentar de novo" remonta só aquela tela.

---

### Task 1: Tirar fornecedores e notas fiscais

**Files:**
- Delete: os controllers, models e resource de fornecedor e nota fiscal.
- Modify: as rotas, a entrada, o histórico, o fechamento mensal, o seeder, a documentação e `relatoriosExcel.ts`.
- Test: `api/tests/Feature/SemFornecedoresENotasTest.php`.

- [x] Testes: não há rotas `api/fornecedores*` nem `api/notas-fiscais*` (404). Uma entrada com `nota_fiscal_id` é criada sem nota e sem a chave `nota_fiscal`. Os totais do mês não têm `notas_fiscais`.
- [x] Run `php artisan test --filter=SemFornecedoresENotasTest`. Expected: 3 falhas antes da remoção, 3 passando depois.
- [x] Run `vendor/bin/pint --test && php artisan test`, e na interface `npx tsc -b && npx oxlint && npm run build`. Expected: tudo verde.

### Task 2: Tela de Inventário

**Files:**
- Create: `web/src/features/inventario/InventarioView.tsx` (lista, filtro, iniciar) e `web/src/features/inventario/InventarioDetalhe.tsx` (contar, conferir, finalizar, resultado).
- Modify: `types/estoque.ts`, `types/navigation.ts`, `components/layout/Header.tsx` e `App.tsx`.

**Interfaces:**
- Produces: `Aba` com `'inventario'`; `Auditoria`, `ItemAuditoria` e `Reconciliacao` em `types/estoque.ts`; `InventarioDetalhe({ auditoriaId: number; onVoltar: () => void })`.

- [ ] A lista usa `GET /auditorias?status=&page=`, com a coluna "contados" vinda de `contagens_count`. "Iniciar inventário" abre uma janela com categoria, observação e o aviso do bloqueio, e manda `POST /auditorias/iniciar`.
- [ ] Contagem: `GET /auditorias/{id}`, um campo por item, salvo com `POST /auditorias/{id}/contagem` só com os campos preenchidos e alterados.
- [ ] "Conferir diferenças" usa `GET /auditorias/{id}/reconciliacao`, mostrando o resumo e as linhas com diferença destacadas. "Finalizar" pede confirmação e manda `POST /auditorias/{id}/finalizar`.
- [ ] Inventário finalizado: só leitura, com sistema × contado × diferença.
- [ ] Run `npx tsc -b && npx oxlint && npm run build`. Expected: sem erros. No navegador, iniciar, contar, conferir e finalizar no banco de demonstração.

### Task 3: Proteção contra tela branca

**Files:**
- Create: `web/src/components/ui/LimiteDeErro.tsx`.
- Modify: `App.tsx` e `main.tsx`.

**Interfaces:**
- Produces: `LimiteDeErro({ children, telaCheia?: boolean })`.

- [ ] Componente de classe com `getDerivedStateFromError`. "Tentar de novo" limpa o erro; "Recarregar a página" chama `location.reload()`. Com `telaCheia`, aparece só "Recarregar".
- [ ] Em volta de cada aba, dentro de `<main key={aba}>`, de modo que trocar de aba remonta o limite. Em volta de `<App />` vai a versão de tela cheia.
- [ ] Verificar no navegador com um erro forçado temporário, que é desfeito depois. Expected: o aviso aparece, o menu funciona e a outra aba abre normalmente.

### Task 4: Testes automáticos

**Files:**
- Create: `api/.github/workflows/testes.yml` e `web/.github/workflows/build.yml`.

- [ ] **API:**
  - um job com PHP 8.4, `composer install`, `.env` a partir do `.env.example`, `key:generate`, `pint --test` e `php artisan test`;
  - um job igual com o serviço MariaDB 11.4 e as variáveis `DB_*` apontando para ele.
- [ ] **Interface:** Node 22, `npm ci`, `npx oxlint` e `npm run build`.
- [ ] Conferir rodando localmente os mesmos comandos, a partir de uma cópia limpa. Depois do envio, conferir no GitHub. Expected: verde.
