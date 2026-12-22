# Como contribuir

Vale para os dois repositórios: `sistema-estoque-ti-api` e `sistema-estoque-ti-web`.

## Fluxo de trabalho

1. Atualize a `main`: `git switch main` e `git pull`.
2. Crie uma branch no formato `tipo/descricao-curta`, sem acentos:
   `git switch -c feat/filtro-sem-responsavel`
3. Faça commits pequenos, seguindo o padrão abaixo.
4. Rode as verificações da seção [Antes de enviar](#antes-de-enviar).
5. Envie a branch (`git push -u origin feat/filtro-sem-responsavel`) e abra um Pull Request para a `main`. Descreva o que mudou e como testar, com print quando a tela mudar.
6. Se a mudança envolve os dois repositórios, abra um PR em cada um, cite um no outro e faça o merge da API primeiro.

## Mensagens de commit

Os commits são escritos **em português** e seguem o [Conventional Commits](https://www.conventionalcommits.org/pt-br/v1.0.0/), uma convenção muito usada em projetos do GitHub:

```
tipo(escopo): descrição curta
```

- **tipo:** o que a mudança é. Veja a tabela.
- **escopo:** a parte do sistema afetada, opcional. Exemplos já usados: `equipamentos`, `auditoria`, `auth`, `security`, `rls`, `api`, `web`, `deps`.
- **descrição:** começa com minúscula e com o verbo no infinitivo ("adicionar", "corrigir"), sem ponto final.

### Tipos

| Tipo | Significado | Quando usar | Exemplo |
| --- | --- | --- | --- |
| `feat` | *Feature*, funcionalidade | Algo novo para quem usa o sistema | `feat(equipamentos): adicionar importação de planilha` |
| `fix` | Correção | Algo estava errado e passou a funcionar | `fix(auditoria): preservar entradas registradas após a contagem` |
| `docs` | Documentação | Só textos, como README e este arquivo | `docs: descrever as rotas da API` |
| `style` | Formatação do código | Espaços, aspas e indentação, sem mudar o que o código faz. **Não é mudança visual da tela** | `style: aplicar o Pint nos controllers` |
| `refactor` | Refatoração | Reorganizar o código sem mudar o comportamento | `refactor(web): separar a tela de histórico em componentes` |
| `perf` | Desempenho | Deixar mais rápido ou mais leve | `perf(estoque): reduzir consultas na listagem` |
| `test` | Testes | Criar ou ajustar só testes | `test(reservas): cobrir o cancelamento de reserva entregue` |
| `build` | Build | Ferramentas e configuração de empacotamento, como Vite e Dockerfile | `build: atualizar a imagem do PHP no Dockerfile` |
| `ci` | Integração contínua | Automações, como o GitHub Actions | `ci: rodar os testes a cada Pull Request` |
| `chore` | Tarefa de manutenção | Limpeza e ajustes que não cabem nos outros tipos | `chore: remover arquivos sem uso` |
| `revert` | Reversão | Desfazer um commit anterior | `revert: desfazer o novo filtro de setores` |

### Como escolher

- Mudou a aparência da tela? Se é novidade, `feat`. Se conserta algo quebrado, `fix`.
- Atualizou dependências? Se corrige falha ou vulnerabilidade, `fix(deps)`. Se é rotina, `chore(deps)`.
- Corrigiu um bug e criou o teste dele? Um commit só, `fix`.
- A mudança cabe em dois tipos? Separe em dois commits.

### Mudança que quebra compatibilidade

Quando a API deixa de aceitar algo que aceitava, ou muda o formato de uma resposta, coloque `!` antes dos dois-pontos e explique no corpo:

```
feat(api)!: exigir o setor na saída de itens

BREAKING CHANGE: POST /estoque/saida passa a recusar requisições sem "destino".
```

### Mensagem com mais detalhes

Quando o título não basta, deixe uma linha em branco e explique o motivo ou liste as mudanças:

```
fix(estoque): impedir saída duplicada em clique duplo

- bloqueia o segundo envio enquanto o primeiro não termina
- mantém o botão desabilitado durante a gravação
```

## Regras gerais

- **Português** nos textos da tela, nas mensagens de erro, nas tabelas e colunas do sistema e nos commits.
- **Nomes que se explicam.** Comente só o motivo de uma decisão que não fica clara no código.
- **Toda correção de bug na API vem com um teste** que falhava antes dela.
- **Nada de segredo no código.** Senhas, chaves e tokens ficam no `.env`.
- **Atualize a [docs/api.md](docs/api.md)** ao criar ou alterar uma rota.

## Regras da API

- **Saldo só muda pelo `LedgerService`.** Nunca altere a tabela `estoques` em outro lugar.
- **`movimentacoes` só recebe inserções.** Não crie rota para editar nem apagar. O mesmo vale para `logs_acesso`.
- **Regra de negócio violada** lança `RegraNegocioException`, com mensagem que o usuário entenda.
- **Rota restrita** usa o middleware `role:`. Inclua a rota nas listas do `PerfisTest`, que falha se alguma ficar de fora.
- **Campo novo na validação:** dê a ele um nome legível em `lang/pt_BR/validation.php`, na lista `attributes`.
- **Validação com limites.** Informe tamanho máximo de texto e valor máximo de número, para o erro não estourar no banco.
- **Listas paginadas** usam `perPage()` e terminam a ordenação por `id`, para não repetir nem pular registros.
- **Datas** são gravadas em UTC. Filtros por dia ou mês usam `config('estoque.fuso_horario')`.
- **Migration já publicada não se altera.** Crie outra.

## Regras da interface

- Telas em `src/features/<funcionalidade>/`. O que for reaproveitado vai para `src/components/ui/`.
- Dados da API passam pelo React Query. Depois de gravar, invalide as consultas afetadas.
- Use `api`, `buscarTodasPaginas` e `mensagemDeErro`, de `src/services/api.ts`.
- Data de hoje vem de `hojeLocalIso()`. O `toISOString()` usa UTC e vira o dia à noite.
- Toda tela trata carregando, lista vazia e erro.
- A tela esconde o que o perfil não pode fazer, mas quem garante o acesso é a API.
- Confira a mudança também na largura de um celular.

## Antes de enviar

Na API:

```bash
./vendor/bin/pint
php artisan test --testsuite=Feature
```

O Pint formata o código. No Windows, use `php vendor/bin/pint`.

Na interface:

```bash
npm run lint
npm run build
```

A interface ainda não tem testes automatizados, então teste no navegador o que você mudou.
