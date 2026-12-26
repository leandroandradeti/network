# Network Monitor — Painel de Infraestrutura e Disponibilidade

Painel web local para inventário e disponibilidade ICMP de dispositivos registrados explicitamente.

**Stack:** PHP 8.2+, PDO/SQLite, HTML5, CSS3, JavaScript e Apache; MySQL/MariaDB é opcional.
**Revisão da documentação:** 26/12/2026.
**Documentação:** este README resume o produto e vincula guias técnicos em [`docs/`](docs/).

> **Aviso:** a configuração inicial é destinada a demonstração e permite acesso não autenticado apenas para uso local. O monitor usa loopback por padrão; configure autenticação, redes permitidas e proteção CSRF antes de expor a aplicação a uma rede. Esta aplicação não substitui monitoramento de produção validado.

## Parte A — Visão geral do projeto

### A.1 Cabeçalho e tecnologias

O backend principal usa PHP sem framework ou Composer, PDO e SQLite. A interface é uma SPA em JavaScript/CSS, sem etapa de compilação. O monitor de rede é executado como um processo CLI separado do HTTP.

### A.2 Resumo executivo

O Network Monitor acompanha dispositivos que já estão registrados e habilitados, registra status e latência e apresenta estatísticas e histórico em um painel. O banco de demonstração é independente e não contém dados reais de infraestrutura.

### A.3 Prévia do sistema

![Prévia do painel do Network Monitor com dados de demonstração](docs/images/dashboard-preview.png)

A prévia mostra o conjunto local de dados de demonstração, com oito dispositivos habilitados. Os valores do painel são lidos do SQLite e não são contadores fixos na interface.

### A.4 Principais recursos

- Painel com temas claro/escuro, categorias, busca, status, detalhes e histórico.
- Monitoramento CLI com concorrência limitada, tempos limite, lotes e bloqueios.
- Cache de status em `device_state` e histórico de transições.
- Inventário separado de câmeras e sincronização XLSM somente leitura.
- Importação/exportação CSV; catálogo opcional em MySQL/MariaDB.
- Relatórios SMTP opcionais, desabilitados por padrão.
- Logs JSON Lines com ocultação de dados, rotatividade e IDs de requisição.

## Parte B — Documentação funcional

### 1. Identificação do projeto

- **Nome:** Network Monitor — Painel de Infraestrutura e Disponibilidade.
- **Tipo:** aplicação web local para inventário de rede e disponibilidade.
- **Estado observado:** implementação em PHP com scripts de demonstração e uma suíte de testes própria.
- **Repositório:** diretório `network/` deste projeto.

### 2. Visão geral

A aplicação combina uma interface/API web com um monitor CLI independente. O painel consulta o SQLite; o CLI executa `ping` apenas para dispositivos registrados e habilitados dentro das redes permitidas.

### 3. Problema atendido

Centraliza status de disponibilidade, latência e eventos de dispositivos registrados, evitando varreduras automáticas da rede e reduzindo consultas repetidas ao histórico completo.

### 4. Escopo e público

Destina-se a desenvolvimento local, demonstração e avaliação técnica. Pode ajudar operadores e desenvolvedores a consultar um inventário monitorado. Nenhum perfil formal de usuário ou implantação gerenciada em produção foi identificado.

### 5. Módulos e recursos

| Módulo | Estado documentado |
|---|---|
| Painel e API de mesma origem | Implementado |
| Inventário, categorias, busca e dispositivos ocultos | Implementado |
| Monitor CLI e status/histórico | Implementado |
| Incidentes e fila SQLite de notificações | Persistência implementada; painel incompleto porque a rota de API solicitada não existe |
| Inventário de câmeras e sincronização XLSM | Implementado; a origem é configurada pelo operador |
| Catálogo CSV e MySQL/MariaDB | Parser/API implementado; catálogo externo opcional |
| Relatórios SMTP | Implementado; desabilitado por padrão |
| Banco de demonstração | Scripts de inicialização, migração, carga, verificação e limpeza |

### 6. Tipos de requisição e operação

Consultas de saúde, painel, estatísticas, categorias, dispositivos, câmeras e histórico; importação/exportação CSV; sincronização de câmeras; ping manual; atualização de IP; alternância de habilitado/desabilitado; controle do agendador; configuração, teste e envio manual de relatórios SMTP.

### 7. Fluxos operacionais

1. Inicialize e migre o SQLite.
2. Carregue os dados de demonstração ou registre/importe dispositivos.
3. Abra o painel, que consulta a API e o SQLite.
4. Execute `php monitor/run.php once` ou mantenha `loop` em execução sob supervisão.
5. O monitor valida o escopo, coleta os resultados em lotes e registra status/histórico.
6. Revise os resultados e logs; o SMTP envia mensagens somente quando configurado e habilitado.

### 8. Regras de negócio

- Apenas dispositivos registrados e habilitados são incluídos no monitoramento em lote.
- O ping manual também exige dispositivo habilitado e rede permitida.
- Varredura automática de sub-redes não está implementada.
- O status atual é armazenado em `device_state`; respostas idênticas não criam eventos históricos duplicados.
- A sincronização de câmeras evita duplicatas por IP e não exclui automaticamente câmeras ausentes na origem.
- O banco de demonstração usa loopback; faixas reservadas para documentação aparecem apenas em fixtures de testes.

### 9. Aprovações e responsabilidades

Nenhum fluxo de aprovação foi identificado no código. O operador que configura a instalação local é responsável por selecionar o banco de dados, as redes permitidas, o arquivo de câmeras e as credenciais opcionais.

### 10. Status e ciclo de vida

Os status incluem `unknown`, `online`, `offline`, `suspect`, `recovering` e `error`; transições e estabilidade são mantidas pelo repositório. Incidentes podem estar `active` ou `resolved`. Os valores podem evoluir pelas regras de `DeviceRepository`.

### 11. Funções e permissões

Nenhum RBAC ou função de usuário foi identificado. HTTP Basic é opcional por meio de `NM_HTTP_USERNAME` e `NM_HTTP_PASSWORD`; quando ambos estão vazios, a API não exige autenticação. Não exponha esta configuração a uma rede.

### 12. Notificações e comunicações

Relatórios diários e envio SMTP manual estão implementados, mas desabilitados por padrão. Incidentes podem criar linhas em `notification_queue`; nenhum worker foi identificado para consumir a fila e enviar notificações.

### 13. Consultas e relatórios

O painel agrega disponibilidade, categorias e latência; os usuários podem consultar detalhes e histórico por dispositivo. Exportação CSV e relatórios por e-mail estão disponíveis. Nenhuma garantia de SLA ou ferramenta externa de análise foi documentada.

### 14. Estado atual do projeto

O banco de demonstração foi inicializado e verificado; o painel e um ciclo do CLI foram exercitados localmente. SMTP, catálogo MySQL e sincronização XLSM exigem configuração e não fazem parte da validação básica.

## Parte C — Documentação técnica

### 15. Arquitetura geral

```mermaid
flowchart LR
    Browser[Navegador] --> Web[Apache / public/index.php]
    Web --> API[app/Api.php]
    API --> Repo[DeviceRepository / CameraSyncService]
    Repo --> DB[(SQLite via PDO)]
    CLI[monitor/run.php] --> Monitor[Monitor]
    Monitor --> Probe[NetworkProbe]
    Probe --> Ping[Processo ping do SO]
    Monitor --> Repo
    Repo --> DB
    API --> Assets[public/assets]
```

O processo HTTP não executa ciclos de monitoramento. A CLI e a API compartilham configuração e banco de dados; bloqueios impedem ciclos simultâneos e verificações concorrentes para o mesmo IP. Consulte [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md).

### 16. Stack de tecnologias

| Camada | Tecnologia observada |
|---|---|
| Servidor | PHP 8.2+; Apache recomendado para XAMPP |
| Acesso a dados | PDO SQLite |
| Banco principal | SQLite |
| Interface | HTML, CSS e JavaScript, sem etapa de compilação |
| Sonda ICMP | Executável `ping`/`ping.exe` do sistema operacional |
| Leitor XLSM | PHP Phar e DOM |
| Catálogo de importação | MySQL/MariaDB opcional via `pdo_mysql` |
| E-mail | SMTP via sockets PHP; TLS exige OpenSSL |
| Testes | Executor próprio `php tests/run.php` |

### 17. Estrutura de diretórios e arquivos

```text
app/                 API PHP e serviços
config/              Configuração de ambiente
database/            Migrações, schema opcional e scripts de demonstração
docs/                Documentação técnica e inventário documental
logs/                Destino local dos logs (ignorado pelo Git)
monitor/             Comandos CLI
public/              Front controller e assets web
py/                  Código Python legado, sem dados corporativos
storage/             Configuração local e cache
tests/               Suíte PHP com SQLite temporário
tools/               Leitor XLSM
```

### 18. Frontend

`public/assets/index.html` e `theme.css` fornecem a interface; o front controller serve assets e a API pela mesma origem. Os recursos incluem temas claro/escuro, busca, filtros, listas, modal, histórico e operações em lote. A prévia está em [`docs/images/dashboard-preview.png`](docs/images/dashboard-preview.png).

### 19. Backend

`app/Api.php` roteia as requisições; `DeviceRepository` consulta e atualiza o domínio; `Database` aplica migrações SQLite; `Monitor` coordena ciclos CLI; `NetworkProbe` gerencia processos de ping; `CameraSyncService` trata câmeras; `EmailService` trata SMTP; e `Logger` registra eventos.

### 20. Rotas e endpoints

| Método | Rota | Finalidade |
|---|---|---|
| GET | `/api/health` | Saúde e quantidade de dispositivos |
| GET | `/api/dashboard`, `/api/stats`, `/api/categories` | Dados agregados |
| GET | `/api/devices`, `/api/devices/disabled`, `/api/category/{category}` | Inventário e filtros |
| GET | `/api/device/{ip}`, `/api/device/{ip}/history?hours=24` | Detalhes e eventos |
| GET | `/api/devices/export.csv` | Exportar inventário |
| POST | `/api/devices/import-csv` | Importar; exige catálogo MySQL configurado |
| POST | `/api/devices/batch-toggle` | Habilitar/desabilitar dispositivos em lote |
| POST | `/api/device/{ip}/toggle-enabled` | Alternar habilitação de um dispositivo |
| POST | `/api/device/{ip}/ping` | Ping manual |
| PUT | `/api/device/{ip}/ip` | Atualizar um IP |
| GET | `/api/cameras` | Inventário de câmeras e auditoria de sincronização |
| POST | `/api/cameras/sync` | Sincronizar a pasta de trabalho configurada |
| GET | `/api/scheduler/status` | Estado do agendador |
| POST | `/api/scheduler/start`, `/api/scheduler/stop` | Iniciar/pausar o loop |
| GET/POST/PUT | `/api/email/config` | Ler/salvar configuração sem retornar a senha |
| POST | `/api/email/config/reset`, `/api/email/test`, `/api/email/send-report` | Redefinir, testar e enviar um relatório SMTP |

Os endpoints e as validações estão implementados em `app/Api.php`; consulte [`docs/API.md`](docs/API.md) para detalhes.

**Inconsistência conhecida:** a interface chama `GET /api/incidents?status=...`, mas essa rota não foi encontrada em `app/Api.php`; a lista de incidentes não pode ser carregada pela API atual.

### 21. Banco de dados

O SQLite é o banco de dados autoritativo para monitoramento e histórico. O schema versionado está na versão 3: `devices`, `status_history`, `device_state`, `cameras`, `camera_sync_history`, `ping_history`, `incidents`, `notification_queue` e `monitor_settings`. O catálogo MySQL opcional é usado apenas para importações e não substitui o histórico do SQLite. Consulte [`docs/DATABASE.md`](docs/DATABASE.md).

### 22. Segurança

A aplicação usa PDO parametrizado, validação de IP/rede, execução de ping sem shell, restrições de upload, leitura XLSM sem Excel/macros, ocultação de segredos e regras de acesso do Apache. A configuração de demonstração não habilita autenticação. O código não implementa proteção CSRF completa para todas as operações; consulte [`docs/SECURITY.md`](docs/SECURITY.md) antes de expor a aplicação.

### 23. Autenticação e autorização

HTTP Basic é opcional e global; não existem papéis, contas persistentes ou autorização baseada em funções. Algumas operações verificam o cabeçalho `Origin`, mas não há token CSRF universal. O acesso `GET` fica aberto quando as credenciais não estão configuradas.

### 24. Variáveis de ambiente

O arquivo [`.env.example`](.env.example) lista as variáveis `NM_*` aceitas. O bootstrap lê `.env` sem dependência externa e preserva variáveis já definidas no processo. Os principais grupos incluem banco de dados, redes/ping, HTTP Basic, pasta de trabalho de câmeras, SMTP/e-mail e logs. Nunca confirme segredos reais.

### 25. Dependências e ferramentas

PHP 8.2+ com `pdo_sqlite`, `sqlite3`, `mbstring` e `openssl`; Phar e DOM são necessários para sincronização XLSM. `pdo_mysql` é necessário apenas ao usar o catálogo MySQL. O fluxo principal não usa Composer, npm nem dependências instaladas no projeto. `tools/read_xlsm.py` não é chamado pelo fluxo PHP.

### 26. Integrações

- Sistema operacional: processo `ping` com argumentos restritos.
- SMTP: opcional, vazio/desabilitado por padrão.
- MySQL/MariaDB: catálogo opcional para importação CSV.
- XLSM local: leitura OOXML PHP (Phar/DOM) somente quando uma pasta de trabalho está configurada; macros não são executadas.
- IA, webhooks e outras integrações externas: não identificadas.

### 27. Logs e monitoramento

O logger grava linhas JSON em `logs/`, com canais, IDs de requisição, ocultação de dados e rotatividade; operações lentas têm limites configuráveis. Os logs são dados locais e ficam fora do Git. Consulte [`docs/LOGGING.md`](docs/LOGGING.md).

### 28. Testes e qualidade

`php tests/run.php` usa SQLite temporário e testa migrações, transições/cache, sondagem/bloqueios em loopback, CSV, API, câmeras, SMTP mascarado e logs. Nenhum pipeline CI, PHPUnit instalado ou teste automatizado de navegador foi identificado neste snapshot. Consulte [`docs/TESTING.md`](docs/TESTING.md).

### 29. Engenharia e decisões técnicas

- `device_state` mantém eficientes as consultas do status atual.
- O histórico de status registra eventos/transições em vez de cada ping idêntico.
- Os bloqueios usam `flock`; ping não é executado por meio de shell.
- Migrações são aditivas e versionadas via `PRAGMA user_version`.
- A configuração de demonstração não aponta para um banco legado.
- Execução e retenção do monitor são feitas pela CLI, fora da API HTTP.

## Parte D — Instalação, operação e manutenção

### 30. Pré-requisitos

Windows com XAMPP/PHP 8.2+, Apache e as extensões listadas na seção 25. O executável PHP da CLI deve estar disponível. `pdo_mysql` só é necessário para o catálogo MySQL opcional; Python não é necessário nos fluxos PHP documentados.

### 31. Instalação

Coloque o clone em `C:\xampp\htdocs\network-monitor` ou configure o DocumentRoot do Apache para apontar para `public/`. Habilite `mod_rewrite` e `AllowOverride`, conforme descrito no [`guia de configuração local`](docs/LOCAL_SETUP.md).

### 32. Configuração inicial

```powershell
Copy-Item .env.example .env
php database\demo\init.php
php database\migrate.php
php database\demo\seed.php
php database\demo\verify.php
```

Confirme que o PHP do Apache e da CLI têm as extensões necessárias habilitadas. O banco de demonstração é ignorado pelo Git.

### 33. Primeiro acesso

Inicie o Apache e abra `http://localhost/network-monitor/`. O banco de demonstração contém categorias e status iniciais. O monitor contínuo não precisa estar em execução para abrir o painel.

### 34. Execução e uso

O painel consulta dados SQLite ao vivo. Para atualizar o status ICMP, execute um ciclo da CLI; para execução recorrente, use `loop` sob supervisão. Importações ou integrações opcionais exigem configuração local.

### 35. Comandos operacionais

```powershell
php database\demo\init.php
php database\migrate.php
php database\demo\seed.php
php database\demo\verify.php
php monitor\run.php once
php monitor\run.php loop
php monitor\sync-cameras.php
php tests\run.php
```

`php database\demo\clean.php --force` remove apenas o banco de demonstração e seus arquivos auxiliares. Não execute se precisar preservar dados locais.

### 36. Guia do usuário

Use a navegação lateral para acessar painel, categorias, todos/dispositivos ocultos e câmeras; pesquise por nome ou IP; abra detalhes para consultar o histórico; use importação/exportação CSV; e habilite/desabilite dispositivos antes de monitorá-los. A navegação de incidentes está presente, mas a visualização não consegue carregar dados até que a rota `/api/incidents` exista.

### 37. Infraestrutura e implantação

O destino documentado é local/XAMPP. Prefira `public/` como DocumentRoot e mantenha `app/`, `config/`, `database/`, `storage/`, `logs/`, `tests/`, `docs/` e `py/` fora do acesso direto pela web. Implantação em produção, TLS e operações de serviço não foram validados.

### 38. Manutenção e suporte

Faça backup do SQLite antes de migrações ou alterações de retenção; monitore logs e permissões; use versões compatíveis do PHP na CLI e no Apache; mantenha SMTP e MySQL desabilitados caso não sejam necessários. Logs e bancos locais não devem ser publicados.

### 39. Solução de problemas

| Sintoma | Verificação |
|---|---|
| Erro do SQLite | Verifique `pdo_sqlite`, `NM_DATABASE_PATH`, existência do arquivo e permissões de escrita |
| Painel sem dados | Execute init, migrate e seed para o banco de demonstração |
| Ping não responde | Verifique cadastro/status habilitado, CIDR permitido, `ping.exe` e tempo limite |
| CSV indisponível | Configure o catálogo MySQL e `pdo_mysql`; o monitor principal continua disponível |
| Falha na sincronização XLSM | Configure um arquivo local legível e as extensões PHP Phar/DOM; verifique cabeçalhos |
| E-mail não é enviado | Habilite SMTP explicitamente e verifique OpenSSL/servidor/porta |
| Apache bloqueia a rota | Verifique `mod_rewrite`, `AllowOverride` e DocumentRoot |

Consulte [`docs/OPERATIONS.md`](docs/OPERATIONS.md) e [`docs/LOGGING.md`](docs/LOGGING.md).

### 40. Perguntas frequentes

**Preciso do MySQL?** Não; somente para o catálogo de importação CSV.

**O monitor precisa estar em execução para abrir o painel?** Não.

**A demonstração faz ping em redes externas?** Não; o escopo padrão é loopback.

**O processamento XLSM executa macros?** Não; lê apenas OOXML.

**A autenticação é obrigatória?** Não; HTTP Basic é opcional, portanto configure-o antes da exposição.

**Posso usar isto em produção?** Não sem revisar segurança, rede, backups, autenticação e implantação.

## Parte E — Governança e referências

### 41. Pendências e melhorias futuras

- Completar a proteção CSRF uniforme e reforçar a autorização antes da implantação remota.
- Implementar ou remover a chamada da interface para `GET /api/incidents`; a rota está ausente no backend atual.
- Validar um consumidor para `notification_queue`; nenhum worker foi identificado.
- Testar integrações SMTP, MySQL e XLSM em ambientes configurados.
- Definir uma licença, política de contribuição e canal de reporte de vulnerabilidades.

### 42. Roadmap e evolução

Nenhum roadmap ou cronograma aprovado foi encontrado no repositório. Os itens da seção 41 são pendências técnicas observadas, não compromissos de entrega.

### 43. Controle de versão

A branch principal local é `main`. Política SemVer, tags de lançamento e compatibilidade de versões não estão documentadas. Migrações SQLite usam `PRAGMA user_version` (atualmente até a versão 3).

### 44. Registro de alterações

Não há arquivo CHANGELOG neste snapshot. Use o histórico Git do novo repositório para acompanhar alterações; confirme tags/releases antes de distribuir binários.

### 45. Contribuição

Nenhum `CONTRIBUTING.md` ou fluxo formal de pull request foi identificado. As alterações devem preservar os dados fictícios de demonstração, atualizar a documentação relacionada e executar `php tests\run.php`.

### 46. Licença

Nenhum arquivo `LICENSE` foi encontrado. Os direitos de uso e redistribuição ainda precisam ser definidos pelo mantenedor.

### 47. Responsáveis e contatos

O responsável técnico e o canal de contato não estão documentados neste repositório. Use os mecanismos de contato do repositório hospedado após aprovação do mantenedor.

### 48. Documentação adicional e referências

- [Arquitetura](docs/ARCHITECTURE.md)
- [API](docs/API.md)
- [Banco de dados](docs/DATABASE.md)
- [Configuração local](docs/LOCAL_SETUP.md)
- [Segurança](docs/SECURITY.md)
- [Desempenho](docs/PERFORMANCE.md)
- [Logs](docs/LOGGING.md)
- [Operações](docs/OPERATIONS.md)
- [Testes](docs/TESTING.md)
- [Interface do usuário](docs/UX_UI.md)
- [Inventário da documentação](docs/inventory/INVENTARIO-DOCUMENTACAO.md)
- [Estado da documentação](docs/inventory/STATUS-DOCUMENTACAO.md)
