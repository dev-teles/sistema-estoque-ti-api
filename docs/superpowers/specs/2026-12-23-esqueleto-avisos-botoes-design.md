# Esqueleto de carregamento, avisos suaves e resposta ao clique

Continuação do [efeito de suavidade](2026-12-23-efeito-suavidade-design.md), com as mesmas regras: entradas de até 0,2 s e nada de animação com "reduzir movimento".

## O que muda

- **Carregamento:** onde a tela mostra "Carregando...", aparecem barras cinza pulsando devagar, no formato do que vai chegar.
  - **Tabelas:** Estoque, Equipamentos, Histórico, contas e logs da Equipe.
  - **Listas:** Clínicas, Itens inativos e Retiradas.
  - **Página inicial:** os três indicadores e os dois painéis.
  - **Fica como está:** o texto da abertura do sistema, que agora pulsa, e a opção "Carregando..." dentro do seletor de clínica, que não pode ter barras.
  - **Leitor de tela:** continua lendo "Carregando...".
- **Avisos:** os 18 avisos entram com um esmaecimento rápido.
  - **Avisos de sucesso:** somem sozinhos depois de 4 s, esmaecendo.
  - **Avisos de erro:** ficam até a pessoa agir.
  - **Leitores de tela:** o sucesso é anunciado como status, e o erro como alerta.
- **Botões:** ao apertar, encolhem 3% enquanto o botão estiver pressionado. Botão desativado não reage.

## Abordagens consideradas

- **Componentes pequenos e CSS, escolhida:** `LinhasCarregando`, `ListaCarregando` e `PainelCarregando` para o esqueleto, e `Aviso` para os avisos, com o sumiço do sucesso dentro do próprio componente. A resposta ao clique é uma regra de CSS para todos os botões.
- **Só CSS nos avisos:** sumir com `animation-fill-mode` deixa o espaço ocupado. Além disso, a mesma mensagem não reapareceria.
- **Biblioteca de esqueleto:** seria uma dependência a mais para algo que meia dúzia de linhas resolve.

## Decisões de quem constrói

- **A mesma mensagem duas vezes:** o `Aviso` guarda qual texto já sumiu. Uma mensagem nova aparece de novo. As telas limpam a mensagem antes de cada ação, e isso faz o componente remontar. A criação de contas na Equipe não limpava e passou a limpar quando o envio começa.
- **Saída do aviso:** a saída usa só opacidade com `forwards`, sem `transform`, para não prender janelas fixas.
- **Regra dos botões:** fica fora das camadas do Tailwind. Ela vence qualquer utilitário, e hoje nenhum botão usa `scale`, `translate` ou `rotate`.
