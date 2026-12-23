# Efeito de suavidade Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** entradas suaves na troca de aba e nas janelas, volta ao topo ao trocar de aba e rolagem suave, sem passar de 0,2 s.

**Architecture:** animações de entrada em CSS puro (`web/src/index.css`), ativas só com `prefers-reduced-motion: no-preference`. A troca de aba reinicia a animação com `key={aba}` no `<main>` e volta ao topo com `window.scrollTo`. Cada janela ganha a classe `janela-fundo` no fundo; a caixa é animada como filha direta.

**Tech Stack:** React 19, TypeScript, Tailwind 4, Vite. Sem executor de testes na interface: a verificação é `npx oxlint`, `npm run build` e o navegador.

**Spec:** `api/docs/superpowers/specs/2026-12-23-efeito-suavidade-design.md`

## Global Constraints

- Nenhuma animação passa de 200 ms.
- Nada de animação de saída: a janela fecha na hora.
- Nenhuma dependência nova.
- Sem `animation-fill-mode` nas animações com `transform`.
- As transições de cor existentes ficam como estão.

## Review Focus

- Usuário com "reduzir movimento" ativado: nenhuma animação, e a volta ao topo é instantânea.
- Janela aberta logo depois de trocar de aba: precisa aparecer na tela inteira, não presa ao `<main>` durante a animação.
- Abrir uma janela com a página rolada para baixo: a caixa fica centralizada na área visível.
- Troca de aba pela página inicial (atalhos do Início) também volta ao topo.
- Janela de senha, que fica no cabeçalho: recebe o mesmo efeito.

---

### Task 1: Animações e troca de aba

**Files:**
- Modify: `web/src/index.css`
- Modify: `web/src/App.tsx`

**Interfaces:**
- Produces: classes CSS `tela-entra` (troca de aba) e `janela-fundo` (fundo da janela; anima também a filha direta).

- [ ] **Step 1:** Em `index.css`, criar `@keyframes` `tela-entra` (opacidade 0 → 1, `translateY(6px)` → nada, 200 ms), `fundo-entra` (opacidade, 150 ms) e `janela-entra` (opacidade e `scale(0.97)` → nada, 180 ms), todos `ease-out`, e dentro de `@media (prefers-reduced-motion: no-preference)` aplicar: `html { scroll-behavior: smooth }`, `.tela-entra`, `.janela-fundo` e `.janela-fundo > *`.
- [ ] **Step 2:** Em `App.tsx`, no `Painel`: `<main key={aba} className="... tela-entra">` e um `useEffect` em `[aba]` com `window.scrollTo({ top: 0 })` (sem `behavior`, para seguir o CSS e respeitar "reduzir movimento").
- [ ] **Step 3:** Run `npx tsc -b && npx oxlint`. Expected: sem erros.

### Task 2: Efeito nas 12 janelas

**Files:**
- Modify: `Header.tsx`, `ClinicasModal.tsx`, `EquipamentosView.tsx` (2), `ImportarPlanilhaModal.tsx`, `EstoqueView.tsx` (3), `EquipeView.tsx` (2), `HistoricoView.tsx`, `ReservasView.tsx`

**Interfaces:**
- Consumes: `janela-fundo` da Task 1.

- [ ] **Step 1:** Acrescentar `janela-fundo` à classe de cada `<div className="fixed inset-0 z-50 ...">`.
- [ ] **Step 2:** Run `grep -rc "fixed inset-0" web/src` e `grep -rc "janela-fundo" web/src`. Expected: os mesmos 12.
- [ ] **Step 3:** Run `npx oxlint && npm run build`. Expected: sem erros.

### Verificação no navegador

- Trocar de aba com a página rolada: a tela nova esmaece e sobe; a página volta ao topo.
- Abrir janelas (Senha, Novo Item, Clínicas, uma do Histórico): fundo e caixa entram suaves; Fechar some na hora.
- Conferir pelo console que as regras estão dentro de `prefers-reduced-motion: no-preference`.
