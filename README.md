# Estoque de TI

Sistema interno do **Grupo RioMais** para controlar o estoque de TI: entradas e saídas de itens, reservas para retirada no balcão, equipamentos por patrimônio (notebooks, impressoras e outros), histórico, lista de compras e fechamento mensal.

O sistema tem dois repositórios:

| Repositório | O que é | Tecnologia |
| --- | --- | --- |
| [`sistema-estoque-ti-api`](https://github.com/dev-teles/sistema-estoque-ti-api) (este) | API REST em `/api` | Laravel 12 · PHP 8.3 · MySQL ou MariaDB |
| [`sistema-estoque-ti-web`](https://github.com/dev-teles/sistema-estoque-ti-web) | Interface (SPA) | React 19 · TypeScript · Tailwind 4 · Vite 8 |

Outros documentos:

- [docs/api.md](docs/api.md): todas as rotas da API.
- [CONTRIBUTING.md](CONTRIBUTING.md): padrão de commits, branches e código, para os dois repositórios.

## Rodando o projeto

### Requisitos

- PHP 8.2 ou superior (o Dockerfile usa 8.3), com as extensões `pdo_mysql`, `mbstring` e `zip`. Para os testes, também `pdo_sqlite`.
- Composer 2.
- MySQL ou MariaDB.
- Node.js 20.19 ou superior da linha 20, ou 22.12 em diante.

### API

Crie um banco vazio chamado `estoque_ti`. Depois:

```bash
git clone https://github.com/dev-teles/sistema-estoque-ti-api.git
cd sistema-estoque-ti-api
composer install
cp .env.example .env
php artisan key:generate
```

Ajuste no `.env` os dados do banco (`DB_*`) e do primeiro administrador (`ADMIN_NAME`, `ADMIN_EMAIL` e `ADMIN_PASSWORD`, com no mínimo 12 caracteres). Então:

```bash
php artisan migrate
php artisan estoque:criar-admin
php artisan serve
```

O `estoque:criar-admin` só cria a conta quando ainda não existe nenhum usuário.

Para testar com dados fictícios, use um banco separado e troque os dois comandos do meio por `php artisan migrate --seed`. O seeder cria três contas: `admin@estoque.local` (Admin) e `gestor.ti@estoque.local` e `operador.ti@estoque.local` (ambas Operador de TI), todas com a senha `password`. Ele se recusa a rodar em produção.

### Interface

Em outro terminal:

```bash
git clone https://github.com/dev-teles/sistema-estoque-ti-web.git
cd sistema-estoque-ti-web
npm install
npm run dev
```

| Serviço | Endereço |
| --- | --- |
| Interface | http://localhost:5173 |
| API | http://localhost:8000 |
| Verificação da API | http://localhost:8000/up |

O Vite encaminha `/api` para a porta 8000. Se existirem certificados em `C:/sistema-estoque-ti/certs`, a interface abre em `https`.

### Testes

```bash
php artisan test
```

Os testes usam SQLite em memória e não tocam no seu banco. Um recurso obsoleto do PHP faz o teste falhar, para o aviso aparecer antes de virar erro numa versão nova.

A cada envio ao GitHub e a cada PR, o GitHub Actions roda o Pint e os testes no PHP 8.3 e 8.4 com SQLite, e de novo num MariaDB, onde também desfaz e refaz todas as migrações (`.github/workflows/testes.yml`).

## Variáveis de ambiente

A lista completa está no [.env.example](.env.example). As próprias do sistema:

| Variável | Para que serve |
| --- | --- |
| `APP_KEY` | Assina os tokens de login e criptografa dados no banco. **Guarde uma cópia: sem ela, os dados criptografados não podem ser lidos** |
| `FRONTEND_URL` | Endereços da interface aceitos pela API, separados por vírgula |
| `CORS_ALLOWED_PATTERN` | Opcional. Expressão regular para aceitar outros endereços da interface |
| `TRUSTED_PROXIES` | Proxies que podem informar o IP do cliente. Vazio significa nenhum |
| `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` | Primeiro administrador |
| `AUVO_API_KEY`, `AUVO_API_TOKEN` | Consulta de chamados e tarefas no Auvo. Sem elas, o ambiente local devolve dados fictícios e a produção responde `503` |
| `AUVO_WEBHOOK_SECRET` | Segredo que o Auvo envia no cabeçalho `X-Auvo-Token` |
| `AUVO_CA_BUNDLE` | Caminho de um `cacert.pem`, só se o PHP não encontrar os certificados raiz |
| `ESTOQUE_FUSO_HORARIO` | Fuso usado nos relatórios e filtros por data. Padrão `America/Sao_Paulo` |
| `FORCE_HTTPS` | Com `true`, exige HTTPS também fora de produção |

Nunca envie o `.env` para o GitHub.

## O que o sistema faz

| Tela | Função |
| --- | --- |
| Início | Itens em dia, com estoque baixo e em falta, retiradas pendentes e últimas movimentações |
| Estoque e Itens | Consulta de saldo, entrada, saída, cadastro e inativação de itens |
| Equipamentos | Notebooks, impressoras e outros, por patrimônio, setor e pessoa, com importação e exportação de planilha |
| Retiradas | Reserva de itens, entrega e cancelamento, com busca de chamado no Auvo |
| Histórico | Movimentações, estorno, lista de compras e fechamento mensal em planilha |
| Inventário | Contagem cega do estoque de uma categoria, comparação com o sistema e ajuste dos saldos |
| Equipe de TI | Contas, perfis e registro de acessos. Só para administradores |

### Perfis

Dois perfis: **Operador de TI** (guardado como `gestor`, o antigo Gestor de TI) e **Admin**.

| Ação | Operador de TI | Admin |
| --- | --- | --- |
| Consultar o estoque, dar entrada e saída; reservar, entregar e cancelar retiradas | sim | sim |
| Cadastrar, editar, excluir e importar equipamentos | sim | sim |
| Cadastrar, editar e inativar itens; categorias e clínicas | sim | sim |
| Estornar e gerar relatórios | sim | sim |
| Iniciar, contar, conferir e finalizar inventários | sim | sim |
| Gerenciar contas e ver o registro de acessos | não | sim |

## Regras principais

- **Saldos só mudam pelo `LedgerService`.** Cada operação bloqueia o saldo do item, valida e grava uma movimentação na mesma transação.
- **O histórico não é editado nem apagado.** Um erro se corrige com estorno, que cria uma nova movimentação. Triggers no banco reforçam a regra quando o usuário do banco tem permissão para criá-los.
- **Saldo disponível é o físico menos o reservado.** Com zero, o item está em falta (`critico`); até a quantidade mínima, com estoque baixo (`alerta`); acima dela, em dia (`regular`).
- **Reserva separa, entrega baixa.** Reservar não tira o item do saldo físico. A baixa acontece na entrega.
- **Auditoria bloqueia a categoria.** Enquanto ela está em andamento, saídas, reservas, entregas e estornos da categoria ficam bloqueados. Entradas continuam liberadas.
- **Patrimônio tem 4 dígitos e é único.**
- **Itens são inativados, não apagados,** e podem ser restaurados. A exclusão de equipamento é definitiva.

## Importação de equipamentos

A planilha precisa ser `.xlsx`, ter até 2 MB e 2.000 equipamentos, com as colunas **Setor**, **Patrimônio** e **Equipamento**. A tela mostra uma prévia antes de gravar.

- Patrimônio com menos de 4 dígitos recebe zeros à esquerda (`702` vira `0702`).
- O tipo sai do nome: contém "notebook" ou "impressora". O resto entra como "outro".
- Se a célula de setor traz setor e pessoa juntos, o sistema separa os dois. O que ele não reconhece entra em "Sem setor", com aviso na prévia.
- Patrimônio repetido, já cadastrado ou inválido é ignorado, com o motivo.
- A gravação é única: entram todos os equipamentos novos ou nenhum.
- Tudo entra na Sede Grupo RioMais. Para levar um equipamento a uma clínica, edite-o depois.

## Segurança

- Login por JWT com validade de 8 horas, em cookie `HttpOnly`. As sessões ativas ficam no cache: **limpar o cache da API (`cache:clear` ou `optimize:clear`) desconecta todos os usuários**.
- Trocar a senha encerra as outras sessões da conta. Desativar uma conta também encerra as sessões.
- Limite de tentativas de login por IP e por conta.
- Destino e justificativa das movimentações, observações de reservas e auditorias, e o IP dos acessos ficam criptografados no banco.
- Logins, falhas, saídas e acessos negados ficam no registro de acessos.

## Implantação

### Servidor Windows

Os scripts ficam guardados em [scripts/windows](scripts/windows) e rodam a partir de `C:\sistema-estoque-ti`, a pasta que contém os dois repositórios. Ao alterar um deles aqui, copie-o de novo para lá: o `atualizar-sistema.bat` não faz isso.

| Script | O que faz |
| --- | --- |
| `iniciar-sistema.bat` | Sobe o MariaDB (3306), a interface compilada (5173) e a API (8000) em segundo plano. Compila a interface se a pasta `dist` ainda não existir |
| `parar-sistema.bat` | Encerra os três serviços |
| `atualizar-sistema.bat` | Faz uma cópia de segurança do banco, para os serviços, baixa a `main` dos dois repositórios, instala dependências, roda as migrations, guarda a configuração da API em cache, compila a interface e inicia de novo. Se a cópia falhar, não atualiza nada |
| `backup-banco.bat` | Copia o banco inteiro para `C:\sistema-estoque-ti\backups` (veja abaixo) |
| `agendar-backup.bat` | Agenda o `backup-banco.bat` para todo dia às 22h no Agendador de Tarefas do Windows. Rode uma vez |

Como a configuração da API fica em cache, uma mudança no `.env` só vale depois de rodar o `atualizar-sistema.bat` de novo, ou `php artisan optimize`.

Os scripts esperam PHP, Node.js, MariaDB e Git em `%LOCALAPPDATA%\Programs`, e o banco em `C:\sistema-estoque-ti\mariadb-data`. O endereço da rede (`192.168.100.11`) está escrito no `iniciar-sistema.bat` e no `vite.config.ts` da interface: se o IP do servidor mudar, altere os dois.

O `atualizar-sistema.bat` guarda as alterações locais e tenta reaplicá-las: se houver conflito, ele para e é preciso resolver à mão.

### Cópia de segurança do banco

O `backup-banco.bat` gera um `.zip` com o banco inteiro (estrutura, dados e as travas do livro-razão), lendo a conexão do `.env` da API. Ele confere se a cópia saiu completa, guarda os últimos 30 dias e anota cada execução em `C:\sistema-estoque-ti\logs\backup.log`. Se o banco estiver parado, sobe só durante a cópia.

- **Copiar para outra máquina:** preencha `COPIA_EXTRA` no começo do script com uma pasta de rede, por exemplo `\\outro-pc\backups-estoque`. Uma cópia que fica só no servidor some junto com o disco dele.
- **Mudar quantos dias guardar ou o horário:** `DIAS_GUARDAR` no `backup-banco.bat`, `HORARIO` no `agendar-backup.bat` (rode-o de novo depois).
- **A tarefa agendada** usa o script de dentro do repositório, então cada atualização já traz a versão nova. Ela roda com o usuário que a criou, e só se ele estiver conectado no horário.

Para restaurar uma cópia, rode o `parar-sistema.bat` e, num Prompt de Comando, suba só o MariaDB e carregue a cópia. Depois rode o `parar-sistema.bat` e o `iniciar-sistema.bat`:

```bat
cd %LOCALAPPDATA%\Programs\mariadb\bin
start "" mariadbd.exe --defaults-file=C:\sistema-estoque-ti\mariadb-data\my.ini --bind-address=127.0.0.1 --port=3306
tar -xf C:\sistema-estoque-ti\backups\estoque-estoque_ti-AAAA-MM-DD_HHMM.zip -C %TEMP%
mariadb -u root -e "DROP DATABASE estoque_ti; CREATE DATABASE estoque_ti CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mariadb -u root estoque_ti < %TEMP%\estoque-estoque_ti-AAAA-MM-DD_HHMM.sql
```

Restaurar apaga o que foi lançado depois da cópia: faça antes uma cópia do estado atual com o `backup-banco.bat`.

### Nuvem

- **API:** o [Dockerfile](Dockerfile) foi preparado para o Render. Ao iniciar, o container roda as migrations e cria o primeiro administrador, se ainda não houver usuários.
- **Interface:** o `vercel.json` do repositório web encaminha `/api` para a API publicada. Se o endereço da API mudar, altere esse arquivo.

Quando uma mudança envolve os dois repositórios, publique a API antes da interface.

## Onde fica cada coisa

### API

```
app/Http/Controllers/   recebem a requisição, validam e devolvem a resposta
app/Http/Resources/     formato das respostas
app/Http/Middleware/    perfis, limpeza das entradas e proteção contra robôs
app/Services/           regras: saldos, login, Auvo, planilhas e importação
app/Models/             tabelas e restrições de acesso por perfil
app/Enums/Role.php      perfis
config/                 configurações próprias; o resto usa o padrão do Laravel
lang/pt_BR/             mensagens de validação em português
database/migrations/    estrutura do banco
database/seeders/       dados fictícios
routes/api.php          todas as rotas
tests/Feature/          testes dos endpoints
docs/                   documentação
scripts/windows/        scripts do servidor Windows
```

### Interface

```
src/features/           telas, uma pasta por funcionalidade
src/components/layout/  cabeçalho e menu
src/components/ui/      componentes reaproveitados
src/hooks/useAuth.tsx   login e sessão
src/services/api.ts     acesso à API
src/types/              tipos das respostas
src/utils/              datas, setores e planilhas
```
