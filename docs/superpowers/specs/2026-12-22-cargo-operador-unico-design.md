# Cargo único de Operador de TI — desenho curto

**Pedido:** excluir o cargo "Operador de TI" e transformar o "Gestor de TI" no novo "Operador de TI".
Ficam dois cargos: **Admin** e **Operador de TI** (com todos os poderes do antigo Gestor).

## Decisões (aprovadas)
- Os usuários que hoje são Operador passam para o novo Operador de TI (ganham estorno, catálogo,
  fornecedores/notas, clínicas, auditorias, relatórios, excluir/importar equipamentos). Ninguém perde acesso.
- Por dentro o cargo continua com o valor `gestor`: as travas (triggers) do MySQL bloqueiam o valor
  `operador`, então reaproveitar esse nome travaria o novo Operador. Só o rótulo muda.
- A coluna `users.role` passa a aceitar só `admin` e `gestor` (padrão `gestor`).
- Tela Equipe: escolha entre "Operador de TI" e "Admin TI".
- Webhook do Auvo: usa o primeiro Operador de TI ativo (antes, o primeiro operador).
- Testes que provavam o que o operador antigo não podia fazer saem.

## Abordagens consideradas
1. **Mudar só o rótulo e migrar os usuários (escolhida):** pouco código, nenhuma trava do banco muda.
2. Renomear o valor `gestor` para `operador`: exigiria recriar as triggers do MySQL e trocar o valor em
   todas as travas de rota e de modelo; mais risco sem ganho para quem usa.

## Fora do escopo
- As triggers antigas que checam `operador` ficam no banco sem efeito (ninguém mais tem esse valor).
