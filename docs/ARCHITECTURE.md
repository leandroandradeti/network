# Arquitetura do Network Monitor PHP

## Contexto da migração

A versão antiga fica preservada como referência histórica em `py/` e implementava uma aplicação Flask com SQLite, APScheduler, `ping3`, dez workers concorrentes e uma SPA em JavaScript. O agendamento fazia uma varredura de todos os dispositivos a cada 30 segundos e gravava um registro em `status_history` para cada ping, mesmo quando o estado não mudava.

Na base examinada durante a migração havia 116 dispositivos e 2.046.443 linhas em `status_history`, além de 236 MB de arquivo SQLite. O schema existente tem as tabelas `devices` e `status_history`; a coluna `enabled` já existia. Os índices históricos existentes cobriam IP, categoria e data separadamente, mas as consultas da API buscavam o último histórico repetidamente por dispositivo.

## Decisões de arquitetura

```text
Navegador
  └── public/assets/index.html (SPA existente, same-origin)
        └── public/index.php (router e API JSON)
              ├── app/Api.php
              ├── app/DeviceRepository.php / app/CameraSyncService.php ── PDO SQLite ── py/database/network_monitor.db
              └── app/Monitor.php (somente CLI, nunca dentro de HTTP)
                    ├── app/NetworkProbe.php ── processos ping limitados
                    ├── app/SchedulerControl.php ── estado habilitado/pausado
                    └── app/DeviceRepository.php
  └── database/demo/network-monitor.sqlite (banco público demonstrativo)
```

- PHP 8.2+ sem Composer. A leitura opcional de planilhas `.xlsm` usa Python 3 e somente a biblioteca padrão; o monitor HTTP/ping não depende dela.
- `public/` é o document root. O painel estático está em `public/assets/`; não é carregado de `py/`.
- O default é `database/demo/network-monitor.sqlite`. `NM_DATABASE_PATH` permite apontar para outra base local explícita.
- A migração aditiva cria `device_state`, uma linha por dispositivo, e inicializa esse cache a partir do registro histórico de maior `id`. As chamadas HTTP seguintes usam um `LEFT JOIN` pequeno em vez de procurar o último histórico para cada dispositivo.
- `status_history` legado permanece disponível. Novos registros são gravados somente na primeira observação e em transições de estado; cada ping atualiza o cache de estado e `last_check`.
- A tela consulta `/api/dashboard` em uma única requisição por atualização. Categorias, estatísticas e lista são derivadas por consultas agrupadas/limitadas; não há consulta por dispositivo.
- O processo web não executa uma varredura. O monitor CLI pode rodar um ciclo (`once`) ou permanecer em modo supervisionado (`loop`).

## Ciclo de monitoramento

```text
Ler enabled=1 uma vez
  → validar IP e rede autorizada
  → adquirir lock global do ciclo e lock exclusivo por IP
  → criar processos ping em grupos de no máximo max_concurrent
  → repetir uma vez uma tentativa sem resposta antes de classificar o dispositivo como offline
  → esperar e classificar cada processo com timeout
  → salvar estado e somente as transições em uma transação SQLite
  → aplicar retenção diária e verificar relatório diário
  → liberar locks; aguardar o próximo horário programado (08:00–16:30, a cada 30 min)
```

Locks usam `flock`; uma segunda execução não sobrepõe ciclos e um ping manual não duplica o ping do mesmo IP. Um processo de ping não passa por shell e o IP precisa ser um dispositivo habilitado em uma rede permitida.

## Banco de dados e compatibilidade

| Tabela | Responsabilidade |
|---|---|
| `devices` | Cadastro, categoria, localização e flag `enabled` existentes |
| `status_history` | Histórico legado mais eventos de mudança produzidos pela versão PHP |
| `device_state` | Cache persistente do status atual, resposta e última verificação |
| `cameras` | Metadados CFTV, únicos por IP e ligados ao inventário monitorado |
| `camera_sync_history` | Auditoria das sincronizações, inclusive erros e itens removidos da fonte |

A tabela nova é criada por `php database/migrate.php` ou na inicialização da API/monitor. A migração não renomeia nem apaga colunas ou linhas. Antes de ativar uma base local existente, faça uma cópia consistente do SQLite e pare o backend Python legado para impedir gravações concorrentes.

A migração SQLite versão 2 cria as tabelas `cameras` e `camera_sync_history` sem alterar o histórico existente. A importação `.xlsm` lê OOXML em modo somente leitura e não executa macros. Registros existentes são associados por IP; dispositivos novos são inseridos em `devices` com categoria CFTV e passam pelo mesmo `Monitor`/`NetworkProbe`. Itens ausentes na planilha são marcados como não presentes na fonte, nunca excluídos. Cabeçalhos conflitantes ou não reconhecidos cancelam a importação para evitar associações incorretas. Configure o Agendador de Tarefas para chamar `php monitor/sync-cameras.php` periodicamente; o SHA-256 evita reprocessar conteúdo inalterado.

## Fronteiras de segurança

- SQL parametrizado via PDO; nenhuma entrada é interpolada em comandos shell.
- API same-origin, sem CORS amplo.
- Ping manual só aceita IP válido, cadastrado, habilitado e dentro de `NM_ALLOWED_NETWORKS`.
- Configuração SMTP nunca retorna a senha; o arquivo de configuração fica em `storage/config` e recebe permissões restritas quando o sistema operacional suporta chmod.
- HTTP Basic opcional via `NM_HTTP_USERNAME` e `NM_HTTP_PASSWORD`. Para produção, use também HTTPS/reverse proxy, ACL/firewall e uma conta de serviço com permissões mínimas.
- A aplicação não importa as credenciais do backend antigo; configure credenciais novas por variáveis de ambiente ou pelo painel. Credenciais que tenham sido mantidas no legado devem ser substituídas.

## Limitações deliberadas

- O status OFFLINE representa falha do ping ICMP; dispositivos que bloqueiam ICMP podem estar ativos e serem classificados offline.
- Uma única perda de pacote não marca o dispositivo como offline: o monitor repete o ping uma vez, mantendo o mesmo limite de processos concorrentes.
- O built-in server do PHP serve para validação e ambiente controlado pequeno; produção deve usar Apache/Nginx com PHP-FPM ou FastCGI.
- Em Windows, o timeout do `ping.exe` tem granularidade em milissegundos; em Unix, `ping -W` normalmente tem granularidade em segundos.
- O histórico legado contém amostras de cada ciclo. Novas amostras passam a ser eventos, portanto a densidade histórica antes/depois da migração é diferente.
