# Parâmetros de desempenho

Todos os limites podem ser definidos por variáveis de ambiente; os valores abaixo são defaults no `config/config.php`.

| Variável | Default | Limite/efeito |
|---|---:|---|
| `NM_PING_INTERVAL` | 1800 s | Intervalo entre horários de ping no modo `loop`; mínimo 5 s |
| `NM_TIMEZONE` | `America/Sao_Paulo` | Fuso horário usado pela janela diária do monitoramento |
| `NM_PING_TIMEOUT` | 4 s | Timeout por destino; Windows usa milissegundos e Unix arredonda para segundos |
| `NM_MAX_CONCURRENT_PINGS` | 12 | Máximo de processos `ping` vivos ao mesmo tempo; intervalo 1–64 |
| `NM_PING_BATCH_SIZE` | 12 | Tamanho máximo do bloco de trabalho antes do próximo lote; intervalo 1–500 |
| `NM_DASHBOARD_REFRESH_MS` | 30000 ms | Polling same-origin controlado, mínimo 5 s, máximo 5 min |
| `NM_HISTORY_RETENTION_DAYS` | 365 dias | Limpeza diária de registros mais antigos em `status_history` |
| `NM_SLOW_QUERY_MS` | 250 ms | Registra operações SQLite lentas em `logs/performance.log` |
| `NM_SLOW_REQUEST_MS` | 1000 ms | Registra requisições HTTP lentas em `logs/performance.log` |
| `NM_ALLOWED_NETWORKS` | `127.0.0.0/8` | CIDRs separados por vírgula; outros endereços não são pingados |
| `NM_PING_BINARY` | `ping.exe`/`ping` | Caminho opcional do executável de ICMP |
| `NM_DATABASE_PATH` | `database/demo/network-monitor.sqlite` | Caminho explícito para SQLite local |

## Controles de carga

- O número de processos ping nunca excede `min(NM_MAX_CONCURRENT_PINGS, NM_PING_BATCH_SIZE)`; por padrão, no máximo 12 dispositivos são pingados simultaneamente e o grupo termina antes do próximo lote.
- Cada ciclo é protegido por lock global, e cada endereço tem um lock próprio compartilhado entre ciclo e ping manual.
- A interface não usa WebSocket; uma única chamada `/api/dashboard` substitui as três chamadas paralelas da implementação antiga e não inicia outro refresh enquanto a consulta anterior está ativa.
- O cache `device_state` elimina subconsultas repetidas à tabela de histórico nas rotas de listagem e estatística.
- SQLite usa `busy_timeout`, chaves preparadas e journal WAL. A escrita do resultado do lote é transacional.
- O histórico novo cresce com mudanças de status, não com o número de pings. O limite de retenção é aplicado uma vez por dia.
- O processo CLI aguarda os horários fixos da janela diária (08:00–16:30); a API HTTP não carrega scheduler, threads de ping nem workers persistentes.

## Estimativa do tempo de ciclo

Para `N` dispositivos, `C` concorrências e timeout `T`, o pior caso aproximado de uma rodada é `ceil(N / C) × T`, acrescido do tempo de criação/encerramento dos processos e das gravações. Para 116 dispositivos, 10 processos e timeout de 4 s, o limite teórico é cerca de 48 s se todos expirarem. Ajuste concorrência e timeout com testes graduais na rede autorizada; não aumente concorrência apenas para compensar destinos que descartam ICMP.

Por padrão, os ciclos começam a cada 30 minutos, das 08:00 às 16:30, no fuso configurado em `NM_TIMEZONE`. Os horários são alinhados ao relógio e não há ciclos fora dessa janela. Se um ciclo ultrapassar o próximo horário, o lock evita sobreposição e o scheduler aguarda o próximo horário futuro.

## Procedimento de ajuste

1. Comece com concorrência 5–10 e timeout 2–4 s.
2. Observe `logs/cron.log`, `logs/api.log` e `logs/performance.log`, incluindo a duração (`execution_time_ms`) de cada ciclo/requisição/operação.
3. Se a duração exceder o intervalo, primeiro confirme acessibilidade e timeout necessário; só então ajuste `NM_MAX_CONCURRENT_PINGS`.
4. Verifique CPU, memória, processos `ping` e espaço SQLite no servidor durante ao menos vários ciclos.
5. Mantenha uma cópia de segurança antes de alterar retenção; valores menores removem eventos antigos em cada limpeza diária.
