# Esqueleto, avisos e botões Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** esqueleto no lugar de "Carregando...", avisos que entram suave (e os de sucesso somem em 4 s) e botões que respondem ao clique.

**Architecture:** componentes em `web/src/components/ui/` (`Carregando.tsx`, `Aviso.tsx`) e regras em `web/src/index.css`, animadas só com `prefers-reduced-motion: no-preference`.

**Tech Stack:** React 19, TypeScript, Tailwind 4. Sem executor de testes na interface: verificação com `npx tsc -b`, `npx oxlint`, `npm run build` e o navegador.

**Spec:** `api/docs/superpowers/specs/2026-12-23-esqueleto-avisos-botoes-design.md`

## Global Constraints

- Entradas e saídas de até 200 ms; o pulso do esqueleto é lento (1,4 s) e para com "reduzir movimento".
- Nenhuma dependência nova.
- Leitor de tela continua ouvindo "Carregando..." e os avisos.

## Review Focus

- Mesma mensagem de sucesso duas vezes seguidas: precisa aparecer de novo.
- Aviso de sucesso trocado por outro antes dos 4 s: o novo fica os 4 s inteiros.
- "Reduzir movimento": o aviso de sucesso ainda some, só que sem esmaecer.
- Tabela do Histórico: o esqueleto usa 9 ou 8 colunas, conforme o perfil.

---

### Task 1: Esqueleto

**Files:** Create `web/src/components/ui/Carregando.tsx`; Modify `index.css`, `App.tsx`, `InicioView.tsx`, `EstoqueView.tsx` (tabela e inativos), `EquipamentosView.tsx`, `HistoricoView.tsx`, `EquipeView.tsx` (2 tabelas), `ClinicasModal.tsx`, `ReservasView.tsx`.

**Interfaces:**
- Produces: `LinhasCarregando({ colunas: number; linhas?: number })` (linhas `<tr>`), `ListaCarregando({ linhas?: number })`, `PainelCarregando()`; classes `esqueleto` e `pulsando`.

- [ ] Criar os componentes, com o primeiro elemento trazendo `<span className="sr-only">Carregando...</span>`.
- [ ] Trocar os "Carregando..." das tabelas, listas e do Início; `pulsando` no texto da abertura.
- [ ] Run `npx tsc -b && npx oxlint`. Expected: sem erros.

### Task 2: Avisos

**Files:** Create `web/src/components/ui/Aviso.tsx`; Modify os 12 arquivos com avisos.

**Interfaces:**
- Produces: `Aviso({ tipo: 'sucesso' | 'erro'; children: string })`; classes `aviso-entra`, `aviso-sai`.

- [ ] Criar `Aviso` (sucesso: `role="status"`, some em 4 s com 200 ms de saída; erro: `role="alert"`).
- [ ] Trocar os 18 `<div className="border-l-2 ...">` por `<Aviso>`.
- [ ] Run `grep -rc "border-l-2 border-\[#" web/src` (fora do `Aviso.tsx`). Expected: 0.

### Task 3: Botões

- [ ] Em `index.css`: `button:not(:disabled):active { transform: scale(0.97) }` dentro do `@media`.
- [ ] Run `npx oxlint && npm run build`. Expected: sem erros.

### Verificação no navegador

- Esqueleto visível ao carregar o Estoque e o Histórico (com a rede lenta ou logo após trocar de aba).
- Alterar senha com senha atual errada (erro fica) e um sucesso de exemplo some em 4 s.
- Botão pressionado com `transform` de `scale(0.97)`.
