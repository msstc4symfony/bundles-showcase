# Архитектура полигона

## Сервисы и процессы

| Сервис compose | Образ | Процесс | Назначение |
|---|---|---|---|
| `gateway` | `app` (APP=gateway) | RoadRunner, 2 воркера | прокси в orders + идемпотентность `POST /orders` |
| `orders` | `app` (APP=orders) | RoadRunner | создание заказа, `GET /orders/{id}` |
| `orders-worker` | `app` (APP=orders) | `messenger:consume payment_processed` | применяет результат оплаты |
| `orders-migrate` | `app` (APP=orders) | one-shot `doctrine:migrations:migrate` | схема до старта `orders` |
| `orders-search-index` | `app` (APP=orders) | one-shot `app:search:create-index` | индекс `orders` с маппингом до старта `orders` |
| `elasticsearch` | `elasticsearch:9.5.5` | single-node, без security | поиск заказов (только orders) |
| `billing` | `app` (APP=billing) | RoadRunner (только `/_/metrics`, `/_/healthcheck/*`) | — |
| `billing-worker` | `app` (APP=billing) | `messenger:consume process_payment` | платёж + ответ `PaymentProcessed` |
| `billing-scheduler` | `app` (APP=billing) | `messenger:consume scheduler_billing scheduler_billing_sweeps` | расписание `billing`: `ReconcilePayments` каждые 15 с (SLO `billing.reconcile_payments`); ручное расписание `billing_sweeps` (`BillingSweepsSchedule`): `SweepExpiredHolds` каждые 20 с (SLO `billing.sweep_expired_holds`) |
| `billing-migrate` | `app` (APP=billing) | one-shot миграции | — |
| `gateway-sampled` | `app` (APP=gateway) | RoadRunner | gateway с `TRACING_SAMPLING_RATIO=0.5` (у `gateway` env по умолчанию `1`) — только для `sampling.feature`; Prometheus его не скрейпит |
| `baggage-echo` | `php:8.5.13-cli` | `php -S` + `docker/baggage-echo/echo.php` | хост вне `allowed_hosts` gateway: логирует `trace_id`, `path`, `traceparent`, `tracestate`, `baggage` для e2e (кроме `/_/*`); gateway ждёт его healthy только ради `up --wait` перед e2e |
| `alertmanager` | `prom/alertmanager:v0.34.0` | конфиг `docker/observability/alertmanager.yml` (собран, не редактировать) | получает алерты Prometheus (`alerting` в `prometheus.yml`), SLO-маршруты → `slo-page`/`slo-ticket` |
| `prometheus-backfill` | `backfill` (`app` APP=orders + promtool + prometheus, root) | one-shot `docker/prometheus-backfill/backfill.sh` | 60 дней сырых счётчиков `orders.search_index` availability (`app:slo:backfill`, `instance="backfill"`) и записанных серий её recording rules (`app:slo:backfill-recorded` против временного Prometheus на `127.0.0.1:9091` внутри контейнера, по проходам) блоками в пустой том `prometheus-data` до старта Prometheus; непустой том → `skipped`. Обе команды — демо-инструменты: зарегистрированы и в образе `orders`, но запускаются только этим сервисом, в runtime orders не участвуют |
| `alert-recorder` | `php:8.5.13-cli` | `php -S` + `docker/alert-recorder/recorder.php` | webhook обоих получателей; `GET /` — все уведомления, `GET /?since=N` — начиная с N-го (e2e: «новые» после запомненного числа), `DELETE /` — сброс (вручную) |
| `e2e` (profile `e2e`) | `e2e` | Behat 4 (`behat.php`) | сценарии; docker CLI для `@chaos` |

Три приложения независимы (свой `composer.json/lock`, свой Kernel), общий только `docker/php/Dockerfile`.

## Транспорты и сообщения

- `ProcessPayment(orderId, amount)`: orders → RabbitMQ `process_payment` → billing-worker.
- `PaymentProcessed(orderId, approved)`: billing → `payment_processed` → orders-worker.
- Классы сообщений дублируются в обоих приложениях с одинаковым FQCN (`App\Message\…`), сериализатор — `symfony_serializer` (JSON).
- orders в `wrapInTransaction` делает `flush()` и только потом `dispatch(ProcessPayment)`: ошибка БД не публикует
  сообщение, упавший AMQP откатывает заказ. Публикация всё равно раньше COMMIT → `PaymentProcessed` может обогнать
  коммит: handler бросает `OrderNotVisibleYet`, транспорт `payment_processed` ретраит 5× (500 мс ×2, ~15 с).
  Исчерпавшие ретраи сообщения уходят в failure transport `failed` (Doctrine, таблица `messenger_messages`,
  `FAILED_TRANSPORT_DSN`; в тестах in-memory) — `messenger:failed:show|retry`. Outbox не сделан.
- `amount` ограничен `App\Application\Order\Create\Input::MAX_AMOUNT` (INT4 Postgres) → 422, а не 500.
- Создание заказа — `App\Application\Order\Create\Action` (logic-bundle): контроллер получает его как
  `ActionInterface` через `#[Autowire(service: Action::class)]` — под этим id лежит `ActionPipeline` (логирование +
  валидация `Input`), а не сам класс. Ответ 422 по-прежнему даёт `MapRequestPayload`, middleware валидации — второй
  рубеж для вызовов не из HTTP. Lock не используется (идемпотентность — в gateway). `OutputLogBuilder` кладёт
  `order_id/status/amount` в запись `Finish application action`.
- Вокруг Action в orders два бриджа (с 2026-10-12 UTC): `profiling-bridge-logic` (priority 500, спан
  `action App\Application\Order\Create\Action`, дочерний к `request orders_create`) и `metrics-bridge-logic` (400,
  `symfony_logic_action_duration_histogram_seconds{action, outcome}`); оба снаружи логирования (300). Через
  metrics-bridge-profiling спан Action попадает и в `symfony_profiling_span_duration_histogram_seconds`.
- Третий бридж (с 2026-10-13 UTC) — `tracing-bridge-logic` (600, самый внешний): Action пишет логи и шлёт
  `ProcessPayment` в своём span id (`extra.span_id`), `extra.parent_span_id` = span HTTP-запроса orders.
  tracing-bundle ^1.2 во всех трёх приложениях (бридж ^1.1 строит span Action через `TraceContext::withChildSpan()`): исходящий `traceparent`/`TraceStamp` несёт span отправителя, поэтому
  дерево по логам сквозное: клиент → gateway → orders (запрос) → Action → billing-worker → orders-worker. Это
  проверяет e2e-сценарий «The logs of one order rebuild its call tree across processes».
- Сервисы и воркеры с `restart: unless-stopped`: `messenger:consume --time-limit=3600` штатно выходит раз в час.
- Повторная доставка: billing отвечает сохранённым исходом (уникальность по `order_id`), orders не переводит уже `paid/declined` заказ.

## Elasticsearch (orders)

- FOSElasticaBundle ^7.2 + `ruflin/elastica` ^8.0 (явно, чтобы не взять Elastica 9). Клиент `fos_elastica.client.default`
  (`ELASTICSEARCH_URL`), индекс `orders`: `id`/`status` keyword, `amount` scaled_float (×100), `createdAt` date.
- Порт `App\Search\OrderIndex`, адаптер `ElasticaOrderIndex` (сервис `fos_elastica.index.orders`). Action создания заказа
  индексирует **после** коммита транзакции; любой `Throwable` логируется (`Order … was not indexed`) и не ломает 201.
- Семантика снимка: документ — заказ на момент создания, `PaymentProcessed` индекс не обновляет; документ, чья
  индексация упала, потерян — команды переиндексации (populate) нет. Doctrine-listener FOS не используется.
- Индекс создаёт one-shot `orders-search-index`: `app:search:create-index` запускает публичную `fos:elastica:create
  --index=orders` через консольное приложение, только если индекса нет (`create` падает на существующем, `reset`
  удаляет документы).
- В test-окружении `OrderIndex` = `App\Tests\Support\RecordingOrderIndex` (`when@test`); `ElasticaOrderIndex` там
  публичен только для `ElasticsearchWiringTest`, который проверяет продовую сборку и что ни загрузка ядра, ни сборка
  индекса/чекера readiness не ходят в Elasticsearch (локальный сокет без ответа).
- Readiness: чекер `healthcheck.checker.fos_elastica.client.default` в `non_critical`
  (`config/packages/msstc4symfony_healthcheck.yaml`) — в отличие от Redis, Elasticsearch не нужен, чтобы создавать и
  отдавать заказы. При отказе readiness остаётся up, в `warnings` строка `Elastica connection (…) failed (<причина>)`.
- Пул узлов: приложение переопределяет сервис FOS `FOS\ElasticaBundle\Elastica\NodePool\RoundRobinResurrect`
  (`SimpleNodePool(RoundRobin, App\Search\BoundedPingResurrect)`) — связка с внутренним id FOS; переименование в FOS
  ловит `ElasticsearchWiringTest` в `make check`.

## Redis

| DB | gateway | orders | billing | gateway-sampled |
|---|---|---|---|---|
| кеш (`REDIS_CACHE_DSN`) | 0 | 2 | 4 | 6 |
| метрики (`METRICS_STORAGE_DSN`) | 1 | 3 | 5 | 7 |
| lock (`LOCK_DSN`) | 0 | — | — | 6 |

HTTP-процесс и воркер одного приложения пишут метрики в одну DB → `/_/metrics` сервиса показывает и метрики воркера.
SLO-события (`symfony_slo_events_total`, slo-bundle) лежат в той же DB метрик (gateway 1, orders 3, billing 5): один hash
`PROMETHEUS_:counter:symfony_slo_events_total`. Пример чистки старых ревизий в README slo-bundle использует `-n 4` — здесь
номер DB свой у каждого приложения; `metrics:clear` чистит всю DB метрик приложения.

## Идемпотентность gateway

`IdempotencyStore::remember()` = `symfony/lock` (Redis) вокруг `cache.app->get()`. Lock нужен, т.к. stampede-lock кеша
работает только внутри процесса, а воркеров RoadRunner два. Хранится `{status, body}` ответа orders; 5xx/недоступность
orders → `OrdersUnavailable` → 502 и **не** запоминается.

## Ответы gateway

- Ключ идемпотентности хранит отпечаток тела (sha256): тот же ключ с другим телом → 422 `idempotency_key_reused`.
- Redis/lock недоступен → 503 `idempotency_unavailable` (POST без ключа идёт мимо хранилища).
- `JsonApiListener` ставит формат запроса `json` для всего, кроме `/_/…`: ошибки роутера (404/405) — problem JSON;
  служебные маршруты healthcheck/metrics сохраняют свой текстовый формат.
- orders принимает только JSON (`acceptFormat: 'json'`): form → 415, битый JSON → 400, скаляр/массив/null → 422.

## Образ

Multi-stage: `runtime` (расширения через install-php-extensions с закреплёнными redis-6.3.0 / amqp-2.2.0, build-зависимости
удаляются), `tools` (+composer, git, unzip), `build` (composer install + cache:warmup), `app` (копия из build, `USER www-data`),
`e2e` (от `tools`, root — нужен docker socket).

## Логи

Monolog → `php://stderr` (stdout у RoadRunner — канал протокола воркера), RoadRunner `logs.mode: raw`. Формат —
logger-bundle `SwitchFormatter` → JSON одной строкой. Alloy читает docker-логи **только** контейнеров проекта
(`com.docker.compose.project=bundles-showcase`), метка `service` = имя compose-сервиса. В LogQL поля `extra`
плющатся: `extra_runtime_id`, `extra_caller`; `trace_id`, `span_id`, `parent_span_id` лежат на верхнем уровне записи
(`msstc4symfony_logger.json_top_level_extra`, logger-bundle ^2.1, во всех трёх приложениях). Записи канала `profiling`: сообщение —
цепочка спанов `request x > sql select orders`, `context` — `duration`, `profiling_automatic`, `trace_span_id`, `trace_parent_span_id`.
e2e (`LogLine`, `LokiClient`) читает id с верхнего уровня; `baggage-echo` пишет `trace_id` туда же.

## Порты

Все опубликованные порты на `127.0.0.1`, переопределяются `SHOWCASE_*_PORT` (дефолты 8080/3000/9090/15672/5432).
Loki не опубликован. Локально у владельца 8080 и 3000 заняты → `SHOWCASE_GATEWAY_PORT=18080`, `SHOWCASE_GRAFANA_PORT=13000`,
`SHOWCASE_PROMETHEUS_PORT=19090`, `SHOWCASE_RABBITMQ_PORT=25672`.

## Качество

- `make check`: на каждое приложение `cache:warmup --env=test`, test-БД + миграции, PHPStan (level 9, контейнер **test**),
  PHPUnit; затем PHPStan e2e, cs-fixer, Rector dry-run. Нужен Postgres на `127.0.0.1:5432`.
- CI: `quality.yml` (матрица приложений + e2e-static + style), `e2e.yml` (весь стек + Behat, `@chaos` отдельным прогоном).
- Версии бандлов — релизные теги с Packagist (с 2026-12-04 UTC; раньше — vcs-репозитории GitHub), обновляет bundle-updates.
  Ограничения — нижние границы последних релизов (composer `bump-after-update`); с 2026-10-23 UTC: healthcheck ^2.2,
  logger ^2.1, metrics ^2.2.1, profiling ^2.2, tracing ^2.1.3, metrics-bridge-profiling ^2.0, `logic-bundle ^2.0` (orders; на rc.1 через
  `^2.0@rc` до финального тега 2026-10-23 UTC), бриджи logic ^2.0.1, новые metrics-bridge-healthcheck ^1.0 и tracing-bridge-profiling ^1.1 (все приложения),
  sql-labeller ^1.0 (транзитивно через metrics). Полигон остаётся на PHP 8.5.
  С 2026-10-26 UTC: tracing ^2.3.0 (флаг random, `ot=th` при ratio < 1 — showcase ratio не задаёт, провод `03`
  без tracestate), tracing-bridge-otlp ^1.1.0 (`pause_pool`; showcase его не задаёт — пауза в файлах, по контейнеру).
  С 2026-11-22 UTC: metrics ^2.3 (роутерные 404 и error-страницы попадают в `http_response`, см. known-issues).
  С 2026-11-22 UTC: slo-bundle ^1.0.0-rc.4 (все приложения; rc.4 — consume-only хендлеры), slo-bridge-logic и slo-bridge-profiling ^1.0.0-rc.1 (orders);
  RC разрешены только явным RC-ограничением в корневом `require` (`minimum-stability: stable`).
  С 2026-11-25 UTC: slo-bundle ^1.2 (все приложения; SLO на задачах Scheduler), billing — `symfony/scheduler` 8.1.*.
  С 2026-12-01 UTC: slo-bundle ^1.5 (все приложения; консольные команды вне Messenger измеряются как `scheduled_task`).
  С 2026-12-09 UTC: slo-bundle ^1.6 (все приложения; алерт `SloScheduledTaskNotRunning`, gauge `symfony_slo_scheduled_task_last_started_timestamp_seconds{task}`).
  С 2026-12-09 UTC: slo-bundle ^1.7 (все приложения; `#[ScheduledTask]` на сообщении ручного расписания → точка `scheduled_task:message:<FQCN>`).

## SLO (slo-bundle, 2026-11-22 UTC)

| SLO | Точка | Цели (окно 30d) | Стратегия |
|---|---|---|---|
| `gateway.create_order` | маршрут `gateway_create_order` | Availability 99.5, Latency 200ms/99, `StrategyPreference::Dedicated` | dedicated, dedicated |
| `billing.process_payment` | `ProcessPaymentHandler` (`ProcessPayment`) | Availability 99.9, Latency 1s/99 (бакет Messenger) | existing_series, existing_series |
| `orders.create_order` | Action `App\Application\Order\Create\Action` | Availability 99.9, Latency 300ms/99 (не бакет logic) | existing_series, dedicated |
| `orders.search_index` | операция в `ElasticaOrderIndex::add()` (`msstc4symfony_slo.operations`) | Availability 99, Latency 100ms/99 | dedicated, dedicated |
| `billing.reconcile_payments` | задача Scheduler `App\Scheduler\ReconcilePayments::__invoke` (`#[AsPeriodicTask(15, schedule: 'billing')]`, billing-scheduler) | Availability 99, Latency 5s/99 (deadline = порог 5s) | dedicated, dedicated |
| `billing.sweep_expired_holds` | сообщение `App\Scheduler\SweepExpiredHolds` (`#[ScheduledTask]`, ручное расписание `#[AsSchedule('billing_sweeps')]` `BillingSweepsSchedule`, каждые 20 с; `#[Slo]` на `SweepExpiredHoldsHandler::__invoke`, точка `scheduled_task:message:App\Scheduler\SweepExpiredHolds`) | Availability 99, deadline 10s, stoppedAfter 5m (declared) | dedicated |
| `billing.close_day` | консольная команда `app:billing:close-day` (`App\Console\CloseDayCommand`, точка `scheduled_task:command:app:billing:close-day`) | Availability 99, deadline 1m | dedicated |

- Остальные маршруты и хендлеры — `#[IgnoreMonitoring(reason)]`, coverage-гейт с дефолтными процентами;
  `SloCatalogTest` каждого приложения закрепляет имена, `point_type`, стратегии и `slo:validate`/`slo:coverage` = 0.
- `generation.selector`: `application: showcase`, `components: [<app>]` (`gateway-sampled` не скрейпится — не входит);
  `output_dir` по умолчанию — `apps/<app>/infrastructure/observability`.
- orders: `SloMiddleware` (slo-bridge-logic, приоритет 350) стоит между `MetricsMiddleware` и `LoggingMiddleware`
  (`CreateOrderActionWiringTest`); slo-bridge-profiling открывает спан `operation orders.search_index`.
- Backfill в orders (`App\Slo`, 2026-11-23 UTC): `app:slo:backfill` (`BackfillHistory` → OpenMetrics сырых счётчиков,
  метки из `GeneratedEventSelector`) и `app:slo:backfill-recorded` (`GeneratedRecordingRules::ofObjective()` →
  `RecordingRules::passes()` → `RecordedHistory` поверх `PrometheusRangeQuery`, POST `/api/v1/query_range` кусками
  ≤ 11 000 точек, шаг = `interval` группы правила). Обе читают сгенерированный `slo-recording.rules.yml` образа;
  опции — через `ConsoleOptions`. `backfill.sh` задаёт окно один раз (`--days`/`--now` сырой команде, `--start`/`--end`
  второй).
- `apps/orders/src/Slo` — **плоское пространство демо-инструментов вне слоёв приложения** (`Application`/
  `Infrastructure`): консольные команды, HTTP/YAML-адаптеры и модель правил вместе. Причина: это не часть runtime
  orders (запускается только one-shot `prometheus-backfill`), и раскладка по слоям не дала бы ничего, кроме
  каталогов; deptrac в showcase нет. Правило зависимостей внутри соблюдено: `RecordingRule(s)`, `RangeWindow`,
  `RangeSeries` не зависят от HTTP/YAML.

### Сгенерированные правила и дашборды (2026-11-22 UTC)

- `make slo-generate` пишет в каждом приложении `infrastructure/observability/{prometheus/slo-{recording,alerts}.rules.yml,
  grafana/dashboards/slo-*.json (6), grafana/provisioning/dashboards/slo.yaml}` — всё коммитится; генератор владеет
  только `slo-*`. `make slo-check` (в конце `make check`): `slo:validate`, `slo:coverage`, `slo:generate --check` по
  приложениям + `make promtool` (`promtool check config` c теми же монтированиями, что в compose → проверяет и правила).
- Монтирования compose: `apps/<app>/infrastructure/observability/prometheus` → `/etc/prometheus/slo/<app>:ro`
  (`rule_files` в `prometheus.yml` — три явных glob), `…/grafana/dashboards` → `/var/lib/grafana/slo/<app>:ro`
  (провайдер `slo`, folder `SLO`, в `docker/observability/grafana/provisioning/dashboards/dashboards.yaml`; file provider
  обходит подкаталоги). Сгенерированный `slo.yaml` **не** монтируется: его путь — константа `/var/lib/grafana/dashboards`,
  то есть каталог провайдера `showcase`; два провайдера на одном каталоге дают дубли.
- Группы правил: `slo-<name>` (interval 1m: короткие окна, алерты) и `slo-<name>-window` (interval 5m: правила окна 30d);
  в Prometheus 8 групп записи (4 SLO × 2) и 4 группы алертов. Окно 30d → retention не меньше окна + 1h (иначе `slo:window:coverage_ratio` не доходит до 1 и ticket-алерты не
  срабатывают); с backfill 60 дней — `--storage.tsdb.retention.time=61d`, данные в томе `prometheus-data`.
- Коллизия дашбордов: у всех трёх приложений `application: showcase`; до slo-bundle rc.3 uid/title зависели только от
  application → 18 файлов давали 6 uid, Grafana провиженила набор одного приложения. С rc.3 uid и title учитывают
  `components` селектора (`SLO: HTTP Routes (showcase: orders)`) → 18 разных uid (проверено `api/search?tag=slo`).
- e2e получает `GRAFANA_URL=http://grafana:3000`.
- С slo-bundle 1.2 (2026-11-25 UTC) дашбордов 7 на приложение (новый `slo-scheduled-tasks.json` у всех, даже без
  задач) → 21 в папке SLO; групп записи 10 (5 SLO × 2), алертов 5. Группа `slo-billing.reconcile_payments` содержит
  `slo:unfinished_runs:step` (незавершённые за deadline запуски — bad во всех целях).

### e2e SLO (2026-11-22 UTC)

- `features/slo.feature` + `SloContext`: загрузка групп/дашбордов, где считается каждая цель (dedicated → `symfony_slo_events_total`,
  existing_series → правило читает `symfony_messenger_message_handled` / `symfony_logic_action`), спан `operation orders.search_index`,
  NoData, ревизия `deadbeef` (1000 bad в Redis gateway DB 1 не двигают `slo:sli:ratio`), `@chaos` 5xx → availability bad, не latency.
  `health.feature`: 201 без ключа идемпотентности при лежащем Redis, счёт SLO после рестарта, bad `orders.search_index` без Elasticsearch.
- Клиенты: `PrometheusClient::{recordingRule, ruleGroups, sample}`, `GrafanaClient`, `DockerClient::exec`, `MetricsStorageClient`
  (redis-cli в контейнере `redis`, создаются лениво); `App\E2e\ScrapeBarrier` — общий барьер «очереди пусты + свежий scrape»; `SteadyScrapesContext` (`#[BeforeSuite]`) ждёт 20 с непрерывных скрейпов всех сервисов.
- `features/scheduler.feature` + `SchedulerContext` (2026-11-25 UTC): good/success-запуски `billing.reconcile_payments`, bad/error при
  ключе `showcase:billing:reconcile:fail` (`SET … EX <n>` в DB из `REDIS_CACHE_DSN` billing-scheduler через `DockerClient::exec`,
  `#[AfterScenario]` удаляет его), равный рост `started_total` и `finished_total` (шаг `MetricsContext` «… and … have grown equally»).
  Проводку расписания (`billing`, каждые 15 с, `ReconcilePayments::__invoke`) проверяет `apps/billing/tests/Integration/BillingScheduleTest`.
- `features/console.feature` + `ConsoleContext` (2026-12-01 UTC): `bin/console app:billing:close-day [--fail]` в
  billing-scheduler через `DockerClient::execResult` → `ExecResult` (docker exec без TTY; ненулевой код — результат, а не исключение; fail-шаг сверяет ещё и текст ошибки команды, потому что код 1 возвращает и сам docker CLI) →
  good/success или bad/error по `task='command:app:billing:close-day'`.
- Шаг `SchedulerContext` «within N seconds the scheduled task "<task>" started at most M seconds ago» (2026-12-09 UTC):
  `time() - max(symfony_slo_scheduled_task_last_started_timestamp_seconds{task='…'})` в [-5, M]; в scheduler.feature
  (reconcile, sweep) и console.feature (после успешного close-day). `<task>` — значение метки PromQL (`\\` в фиче).
- scheduler.feature, сценарий ручного расписания (2026-12-09 UTC): good/success, равный рост started/finished и свежий
  last-started по `task='message:App\\Scheduler\\SweepExpiredHolds'`. Расписание проверяет `tests/Unit/Scheduler/BillingSweepsScheduleTest`.

## Конфигурация бандлов 2.2 (2026-10-23 UTC)

| | gateway | orders | billing |
|---|---|---|---|
| `json_top_level_extra` | trace_id, span_id, parent_span_id | то же | то же |
| `profiling.auto_spans` | `http_client` | `dbal` | `dbal` |
| `metrics.cache.pools` | `cache.app` | — | — |
| `metrics.messenger.queue_depth` | — | `process_payment`, `payment_processed`, `failed`, PT5S | то же |
| `metrics-bridge-healthcheck`, `tracing-bridge-profiling` | да | да | да |

Пул `metrics.cache` (redis) объявлен в `cache.yaml` каждого приложения. e2e-покрытие: `metrics.feature` (healthcheck-метрики,
`cache_request`, глубина очереди, в т.ч. @chaos с остановленным `billing-worker`), `health.feature` (`degraded` при падении
Elasticsearch), `profiling.feature` (SQL/HTTP-спаны и `trace_span_id` в логах), `tracing.feature` (id на верхнем уровне),
`sampling.feature` (20 проб `gateway-sampled`: флаги `03`/`02` и `ot=th:8` по trace id, в Tempo только сэмплированные).

## Alertmanager (slo-bundle 1.1, 2026-11-23 UTC)

- Все три приложения: `generation.alertmanager: { enabled: true }`, получатели по умолчанию `slo-page`/`slo-ticket`;
  `slo:generate` пишет `infrastructure/observability/alertmanager/slo-alertmanager{,-routes}.yml` (коммитятся, у трёх
  приложений байт-в-байт одинаковые: общий `application: showcase`, у алертов нет лейбла компонента).
- `docker/observability/alertmanager.yml` = `alertmanager.base.yml` + фрагмент gateway: `routes` фрагмента — под `route`
  базы (с отступом 2), `inhibit_rules` — в конец. Сборщик `assemble-alertmanager.php` (хостовый `php`, без YAML-библиотеки,
  текстовый: ключи верхнего уровня с колонки 0) отказывается, если фрагменты приложений различаются, если в базе уже есть
  `route.routes` или `inhibit_rules`; `--check` — exit 1 при устаревшем файле (`make slo-check`, CI job `slo-rules`).
- База: корневой получатель `null`, `group_wait` 5s, `group_interval` 10s, `repeat_interval` 1h; webhook
  `http://alert-recorder:8080/slo-page|slo-ticket`, `send_resolved: true`.
- `make promtool` дополнительно: `amtool check-config` на собранном `alertmanager.yml` и на полных
  `apps/*/…/slo-alertmanager.yml` всех трёх приложений.
- Контракт `alert-recorder`: `POST <любой путь>` — тело Alertmanager (JSON, иначе 400) дописывается в
  `/tmp/alert-recorder.jsonl` контейнера, ответ 204; `GET /` — JSON-список `{receivedAt (UTC, Z), receiver, payload}`
  от старых к новым; `DELETE /` — 204, список пуст; прочие методы — 405; `/_/*` — healthcheck. Состояние живёт до
  пересоздания контейнера (`make down`/`up`), `restart` его не чистит. e2e его не сбрасывает (см. known-issues
  «e2e alerting.feature»); `DELETE /` — для ручной отладки.
- e2e env: `ALERTMANAGER_URL=http://alertmanager:9093`, `ALERT_RECORDER_URL=http://alert-recorder:8080`.
