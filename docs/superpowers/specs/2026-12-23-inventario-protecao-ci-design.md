# Inventário, proteção contra tela branca e testes automáticos

> Depois de pronto, a aba e os textos passaram a se chamar **Auditoria**, a pedido. A contagem digitada e não salva fica guardada na aba do navegador até ser salva, para não se perder ao trocar de aba.

Pedido: depois de juntar as branches e criar a cópia de segurança, "aproveitar apenas as rotas de inventário para auditoria", excluir fornecedores e notas fiscais, proteger contra tela branca e rodar testes automáticos.

## Inventário

A tela segue o fluxo que a API já tem (`/auditorias`):

1. **Iniciar:** escolher uma categoria. A partir daí as saídas, retiradas e estornos dessa categoria ficam bloqueados. Entradas continuam valendo.
2. **Contar:** a lista dos itens da categoria, com um campo de quantidade cada. A contagem é cega: quem conta não vê o saldo do sistema. Pode ser salva aos poucos e corrigida.
3. **Conferir:** sistema × contado × diferença, com o resumo de itens contados e divergentes. Um item não contado fica como está.
4. **Finalizar:** confirma, gera os ajustes no estoque e libera a categoria. Não pode ser desfeito.

Depois de finalizado, o inventário mostra o resultado só para leitura. A lista tem filtro por situação (em andamento, finalizados) e paginação.

- **Aba:** "Inventário", depois de Histórico.
- **Perfis:** todos fazem tudo. Depois de juntar as branches, só existem Operador de TI e Admin, e a API não restringe estas rotas.
- **Contagem por salvar:** "Conferir diferenças" pede para salvar antes, para a conferência não usar números velhos.
- **Erros da API:** aparecem no aviso de erro de cada passo. Exemplos: já existe inventário aberto na categoria, ou o saldo ficaria abaixo do reservado ao finalizar.

## Fornecedores e notas fiscais

Saem as rotas, os controllers, os models, o número da nota na entrada e no histórico e a contagem de notas no fechamento mensal.

As tabelas ficam no banco, sem uso: nenhuma migração apaga dados que possam existir no servidor. Se um dia quiserem tirá-las, é uma migração própria, depois de uma cópia de segurança.

## Proteção contra tela branca

O componente `LimiteDeErro` fica em volta do conteúdo de cada aba.

- **Quando uma tela quebra:** aparece "Algo deu errado nesta tela", com "Tentar de novo" e "Recarregar a página". O menu continua funcionando, e trocar de aba já limpa o erro.
- **Em volta do sistema inteiro:** um segundo limite, de tela cheia, só com "Recarregar".

## Testes automáticos (GitHub Actions)

- **API:** Pint e a bateria inteira em SQLite. Um segundo job desfaz e refaz todas as migrações num MariaDB, como no servidor, e roda a mesma bateria nele. Assim aparece o que só o MySQL faz (travas, chaves estrangeiras, gatilhos, desfazer migrações).
- **Interface:** `npm ci`, lint e build.
- **Quando rodam:** em todo envio e em todo PR. Um envio novo na mesma branch cancela o anterior.

## Decisões de quem constrói

- **PHP:** 8.3, a que o README indica, e 8.4, a da máquina de desenvolvimento. O Pint instalado exige 8.3 ou mais.
- **MariaDB:** 11.4 LTS. Os scripts do servidor chamam `mariadbd.exe`, que existe da 10.5 em diante, e o MariaDB 10.4 do XAMPP também passou na bateria.
- **Node:** a LTS do momento (`lts/*`), compatível com o Vite 8.
