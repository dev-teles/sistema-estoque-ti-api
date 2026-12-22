# Equipamento associado à clínica — desenho curto

**Pedido:** associar equipamentos (notebooks, impressoras e outros) às clínicas.

## Decisões (aprovadas)
- Todo equipamento tem um **Local** obrigatório: a Sede Grupo RioMais ou uma clínica. Os já cadastrados
  passam para a Sede.
- **Na Sede:** como hoje, Setor do prédio obrigatório e Pessoa opcional.
- **Numa clínica:** não há setor do prédio (a API recusa "Setor do prédio só vale para a Sede.");
  o campo `pessoa` guarda a **Supervisora**, opcional.
- Lista com coluna Local, filtro por local e busca também pelo nome da clínica; planilha exportada com Local.
- A importação da planilha da equipe (colunas Setor, Patrimônio, Equipamento) grava tudo na Sede.

## Decisões minhas
- Equipamento cuja clínica foi desativada continua editável sem precisar mudar de local; equipamento novo
  (ou que muda de local) só vai para clínica ativa.
- A coluna `setor` passa a aceitar vazio (equipamento de clínica não tem setor).
- O aviso "sem responsável" continua valendo para notebook em uso numa clínica sem supervisora.

## Abordagens consideradas
1. **Coluna `clinica_id` no equipamento e `setor` vazio fora da Sede (escolhida):** mesma regra das baixas.
2. Guardar a clínica dentro do texto do setor: sem filtro confiável nem integridade.
