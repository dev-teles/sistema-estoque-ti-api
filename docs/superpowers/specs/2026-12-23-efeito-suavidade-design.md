# Efeito de suavidade na interface

**Por quê:** deixar o sistema com cara de acabado, sem coisas surgindo de repente, sem deixar mais lento quem usa o dia todo.

**Hoje:** só a cor de botões e linhas muda com transição. A troca de aba é seca e mantém a rolagem da tela anterior. As 12 janelas aparecem num estalo. Não há rolagem suave.

## O que muda

- **Troca de aba:** a tela nova entra com esmaecimento e uma leve subida (cerca de 0,2 s) e a página volta ao topo, deslizando.
- **Janelas:** o fundo escurece aos poucos e a caixa aparece com esmaecimento e leve aumento. Ao fechar, some na hora.
- **Rolagem suave** nas rolagens feitas pelo sistema.
- **Limites:** nada passa de 0,2 s. Quem ativou "reduzir movimento" no sistema operacional não vê animação.
- **Fica igual:** as transições de cor que já existem.

## Abordagens consideradas

- **Só CSS, com classes próprias (escolhida):** animações de entrada em `index.css`, dentro de `prefers-reduced-motion: no-preference`; a troca de aba reinicia a animação com `key` e volta ao topo com `window.scrollTo`. Nenhuma dependência nova.
- **Biblioteca de animação (ex.: Motion):** permitiria animar também a saída das janelas, mas acrescenta dependência e peso para um efeito que deve ser discreto.
- **Componente único de janela:** juntaria as 12 janelas num componente, o que vale por si só, mas mexe em todas as telas e gera conflito com as branches abertas.

## Cuidados (decisões de quem constrói)

- A animação com `transform` não pode ficar aplicada depois de terminar: um ancestral com `transform` prende janelas `position: fixed` (o mesmo defeito do `backdrop-blur` no cabeçalho). Sem `animation-fill-mode`, ela some ao terminar.
- A janela recebe só a classe do fundo; a caixa é animada como filha direta dele, para mexer numa linha por janela.
