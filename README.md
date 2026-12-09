# msstc4symfony bundles showcase

Three small Symfony 8 services that run every [msstc4symfony](https://github.com/msstc4symfony) bundle
together, the way a production system would. The repository serves three purposes:

- **Integration stand.** Each service uses the bundles next to a different third-party stack:
  HTTP client only, Doctrine with Messenger, or mostly Messenger.
- **Showcase.** Run `make up` and `make demo-traffic`, then follow one request through logs,
  metrics and spans in Grafana.
- **Release gate.** A new bundle tag reaches this repository through the `bundle-updates` workflow. Behat e2e
  has to be green before it reaches `main`.

```text
client ──HTTP──▶ gateway ──HTTP──▶ orders ──AMQP: ProcessPayment──▶ billing
                                     ▲                                 │
                                     └──── AMQP: PaymentProcessed ─────┘
```

| Service | What it does | Processes |
|---|---|---|
| `gateway` | Public `POST /orders`, `GET /orders/{id}` and `GET /orders/by-vat/{vatNumber}`. Proxies to orders and makes `POST` idempotent through the `Idempotency-Key` header, using a Redis cache and a Redis lock. | RoadRunner |
| `orders` | Stores the order as `pending`, then sends `ProcessPayment` and indexes the order in Elasticsearch through FOSElasticaBundle. Applies `PaymentProcessed` and moves the order to `paid` or `declined`. | RoadRunner + `messenger:consume payment_processed`; one-shots `orders-migrate` (schema) and `orders-search-index` (Elasticsearch index) before start |
| `billing` | Records the payment. Amounts above `BILLING_DECLINE_ABOVE` (100000, in minor units of the order's currency: EUR 1 000.00, PLN 1 000.00 and JPY 100 000 alike) are declined. Runs the Scheduler task `ReconcilePayments` every 15 seconds and the hand-built schedule task `SweepExpiredHolds` every 20 seconds. | RoadRunner (service routes) + `messenger:consume process_payment` + `billing-scheduler` (`messenger:consume scheduler_billing scheduler_billing_sweeps`) |

Infrastructure: PostgreSQL 18, Redis 7, RabbitMQ 4, Elasticsearch 9 (single node, used by orders). Observability: Prometheus, Alertmanager, Loki, Tempo, Alloy and Grafana.

## Run it

```bash
make up            # build and start everything, wait until healthy
make demo-traffic  # ~60 orders over a minute; prints a trace id to follow
make e2e           # Behat scenarios; @chaos (stops Redis / orders / Elasticsearch) runs last
make down          # stop and drop volumes
```

| What | URL |
|---|---|
| Gateway API | http://localhost:8080/orders |
| Grafana (anonymous admin) | http://localhost:3000, dashboards "Showcase — services" and "Showcase — profiling spans"; 21 generated SLO dashboards in the folder "SLO" |
| Prometheus | http://localhost:9090 |
| Alertmanager | http://localhost:9093 (SLO alerts go to the webhook recorder `alert-recorder`, see [SLO alerts](#slo-alerts)) |
| Tempo API | http://localhost:3200 (traces at `/api/v2/traces/<trace id>`; browse them in Grafana → Explore → Tempo) |
| RabbitMQ management | http://localhost:15672 (guest / guest) |

All ports bind to `127.0.0.1` only. When a port is already taken, override it:
`SHOWCASE_GATEWAY_PORT`, `SHOWCASE_GRAFANA_PORT`, `SHOWCASE_PROMETHEUS_PORT`, `SHOWCASE_ALERTMANAGER_PORT`, `SHOWCASE_TEMPO_PORT`,
`SHOWCASE_RABBITMQ_PORT`, `SHOWCASE_POSTGRES_PORT`.

## Follow one request

```bash
curl -si -XPOST localhost:8080/orders -H 'Content-Type: application/json' \
     -H 'traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01' -d '{"amount":5000}'
```

Use a fresh trace id for each try (`openssl rand -hex 16`), or the Loki query below mixes the runs. The response
carries `traceresponse` with the same trace id (without `traceparent` the gateway starts a trace and
returns it there). In Grafana, open Explore → Loki and run:

```logql
{service=~".+"} | json | trace_id="4bf92f3577b34da6a3ce929d0e0e4736"
```

The same trace id shows up in four processes: `gateway`, `orders`, `billing-worker` and `orders-worker`. In each
of them, `extra_caller` names the caller (`showcase:gateway`, `showcase:orders`, `showcase:billing`, sent in W3C
`baggage`), and `parent_span_id` is a `span_id` logged by that caller.

The gateway sends its baggage to orders only (`msstc4symfony_tracing.baggage.allowed_hosts`, the host of
`ORDERS_URL`); other hosts get `traceparent` and `tracestate` alone. The e2e stand checks it with
`baggage-echo`, a host off the list: the gateway calls it directly and through a 307 from orders
(`GET /_probe/baggage` and `/_probe/redirect`, both on only when `BAGGAGE_ECHO_URL` is set), and the echo
logs that neither call carried baggage.

`gateway-sampled` is the gateway with `msstc4symfony_tracing.sampling.ratio` 0.5 (`TRACING_SAMPLING_RATIO`; the
gateway itself keeps 1). Each new trace's id decides whether it is sampled: its `traceparent` flags are `03` or `02`, a
sampled one sends `tracestate: ot=th:8` (the OpenTelemetry threshold of 0.5), and only sampled traces reach Tempo. The
e2e stand works out each decision from the trace id and checks the flags, the echo's headers and Tempo against it.

The spans of that trace are in Tempo too: every service exports them through
[tracing-bridge-otlp](https://github.com/msstc4symfony/tracing-bridge-otlp) to Alloy's OTLP receiver
(`OTEL_EXPORTER_OTLP_ENDPOINT=http://alloy:4318`), which forwards them to Tempo. In Loki the `trace_id` of a log line
is a link (derived field) that opens the trace in Tempo; from a span, "Logs for this span" goes back to Loki. The span
ids are the `span_id` values of the logs; an outgoing HTTP call's CLIENT span is the `trace_span_id` of its profiling
record, and the called service's request span is its child (tracing-bundle 2.4 sends that id in `traceparent`).

The logs also go over OTLP (`logs.enabled` of tracing-bridge-otlp, Monolog handler `otlp`): Alloy forwards them to
Loki's OTLP endpoint, where they carry the label `service_name`, no `service` label, and `trace_id` / `span_id` as
structured metadata, next to the stderr lines Alloy ships with the label `service` (e2e `traces.feature`). In Grafana the
`trace_id` of both kinds links to Tempo.

Switching a running stack from the 1.x bundles: drain RabbitMQ first — the tracing stamp class moved in 2.0 and
messages stamped by 1.x cannot be decoded.

## What each bundle contributes

| Bundle | Seen here as |
|---|---|
| [logger-bundle](https://github.com/msstc4symfony/logger-bundle) | One JSON log record per line on stderr; `json_top_level_extra` lifts `trace_id`, `span_id` and `parent_span_id` to the top level of the record, while `caller`, `runtime_id` and the container id stay in `extra` |
| [tracing-bundle](https://github.com/msstc4symfony/tracing-bundle) | W3C `traceparent`/`tracestate`/`baggage` carried across HTTP and RabbitMQ in both directions, `traceresponse` on every response; trace-id-based sampling with the OpenTelemetry threshold in `tracestate` (`gateway-sampled`); a fresh runtime id for every request and message on reused workers (`extra_runtime_id` in Loki) |
| [metrics-bundle](https://github.com/msstc4symfony/metrics-bundle) | `/_/metrics` on every service: routes, statuses, latency, outbound HTTP, Doctrine queries per connection name, Messenger messages sent and handled, Elasticsearch requests of the FOSElasticaBundle client (`symfony_elastica_request_success{method="PUT",path="orders/_doc/<id>"}`), errors; opt-in `cache_request` hits and misses of gateway's `cache.app` and `messenger_queue_depth` of the orders and billing transports |
| [healthcheck-bundle](https://github.com/msstc4symfony/healthcheck-bundle) | `/_/healthcheck/liveliness` (used by the compose healthchecks) and `/_/healthcheck/readiness` (Redis, Postgres, RabbitMQ, lock store, Elasticsearch through `fos_elastica.client.default`; `?_format=json` for JSON) |
| [profiling-bundle](https://github.com/msstc4symfony/profiling-bundle) | A span for every request and consumed message; automatic `sql <type> <table>` spans (orders, billing) and `http <METHOD> <host>` spans (gateway) |
| [metrics-bridge-profiling](https://github.com/msstc4symfony/metrics-bridge-profiling) | Span durations exported as the `symfony_profiling_span_duration_histogram_seconds` metric |
| [metrics-bridge-healthcheck](https://github.com/msstc4symfony/metrics-bridge-healthcheck) | Readiness and liveliness runs as `symfony_healthcheck_probe_run{probe,status}`, `symfony_healthcheck_checker_run{checker,probe,status}` (`degraded` for a failed non-critical checker) and `symfony_healthcheck_checker_duration_histogram_seconds` |
| [tracing-bridge-profiling](https://github.com/msstc4symfony/tracing-bridge-profiling) | Every non-detached profiling span runs in its own trace span; its `profiling` record carries `trace_span_id` and `trace_parent_span_id` in `context` |
| [tracing-bridge-otlp](https://github.com/msstc4symfony/tracing-bridge-otlp) | Every sampled profiling span exported over OTLP with the trace and span ids of the logs, HTTP calls as CLIENT spans that the callee's request span hangs under, plus the logs over OTLP; one export per request or message; a stopped collector costs one `OTLP span export failed` and one `OTLP log export failed` warning per 30 seconds and the OTLP records of that time — the stderr lines still reach Loki (e2e `@chaos`) |
| [logic-bundle](https://github.com/msstc4symfony/logic-bundle) | orders creates an order through an `Action` (`src/Application/Order/Create/`): `Start/Finish application action` log records around it and validation of its `Input`. No lock: the gateway idempotency store already serialises duplicate `POST /orders`, and a non-blocking lock would answer 409 instead of the stored response |
| [slo-bundle](https://github.com/msstc4symfony/slo-bundle) | Seven SLOs (see [SLOs](#slos)), one on a Scheduler task, one on a message of a hand-built schedule (`#[ScheduledTask]`) and one on a console command run outside Messenger, all with the run metrics `symfony_slo_scheduled_task_*{task}`, the coverage gate of `make check`, `symfony_slo_events_total{slo,objective,revision,result}` on `/_/metrics`, and the generated recording rules, alerts and Grafana dashboards loaded by Prometheus and Grafana |
| [slo-bridge-logic](https://github.com/msstc4symfony/slo-bridge-logic) | orders: `SloMiddleware` in the Action chain measures `orders.create_order` on the create Action |
| [slo-bridge-profiling](https://github.com/msstc4symfony/slo-bridge-profiling) | orders: every measured operation (`orders.search_index`) runs in a profiling span `operation orders.search_index` |

## Elasticsearch in orders

orders uses FOSElasticaBundle 7.2 with Elastica 8. The `orders-search-index` one-shot creates the `orders`
index with its mapping (`app:search:create-index` runs `fos:elastica:create` unless the index exists). After the order is
committed, `POST /orders` indexes it (`PUT orders/_doc/<id>`); a failed indexing call is logged and the order
is still created. The bundles find the FOSElasticaBundle client on their own: metrics-bundle measures its
requests and healthcheck-bundle adds `Elastica connection (fos_elastica.client.default)` to readiness. orders
creates and serves orders without Elasticsearch, so the check is `non_critical`: the `@chaos` scenario stops
Elasticsearch and expects orders to stay ready with a warning, accept orders, and pass the check again after
the restart. The index holds the order as it was created; a document whose indexing failed is not re-indexed.

## Value objects

The [msstc4php](https://github.com/msstc4php) value objects type the optional parts of an order. `POST /orders`
still takes `{"amount": 5000}` alone (EUR); every other block is optional:

```bash
curl -s -XPOST localhost:8080/orders -H 'Content-Type: application/json' -d '{
  "amount": 1999,
  "currency": "PLN",
  "buyer": {"email": "buyer@example.com", "country": "DE", "vatNumber": "de 123 456 789",
            "contactName": {"family": "O'"'"'Brien", "given": "Siân"}},
  "items": [{"gtin": "4006381333931", "quantity": 2}, {"isbn": "978-0-306-40615-7", "quantity": 1}],
  "payment": {"iban": "DE89 3704 0044 0532 0130 00", "bic": "COBADEFFXXX"}
}'
curl -s localhost:8080/orders/by-vat/DE123456789
```

The answer shows every value in its canonical form (`"vatNumber": "DE123456789"`, `"isbn": "9780306406157"`, the
contact name with its ICAO Latin form `OBRIEN<<SIAN`), except the IBAN, the Russian account and the card, which it shows masked
(`"maskedIban": "******************3000"`, `"maskedCard": "411111******1111"`). `payment` is either a bank account
(`iban`, optional `bic`), Russian bank details `{"ruAccount": "40702810138250123017", "bik": "044525225"}` or
`{"cardNumber": "4111 1111 1111 1111"}` or a USDT payout (below): exactly one of the four shapes. A Russian account shows as `maskedRuAccount`
(`"40**************3017"`) next to its `bik`, a public bank code; the clear account is never in an answer.
An item has exactly one of `gtin` and `isbn`.
A VAT number is public, so the lookup by it answers with a reduced view of each order (`id`, `status`, `amount`,
`currency`, `createdAt`): nothing about the buyer's person, bank or items. Those ids then open `GET /orders/{id}`,
which has no authentication in this stand either, so it leaves the buyer's e-mail and name out too (`null`); only the
`POST` answer, to the client that sent them, carries them. `GET /orders/{id}` still shows the masked IBAN, the masked
Russian account (`maskedRuAccount`) and the public `bik`.

The order also takes an EN 16931 invoice type code, the buyer's postal and electronic address, and another payment
shape, a USDT payout address (all values below are derived placeholders, not real addresses or wallets):

```bash
curl -s -XPOST localhost:8080/orders -H 'Content-Type: application/json' -d '{
  "amount": 5000,
  "currency": "USD",
  "invoiceTypeCode": "381",
  "buyer": {"country": "DE",
            "address": {"lines": ["Musterstraße 1"], "locality": "Musterstadt", "postalCode": "12345"},
            "electronicAddress": "EM:buyer@example.com"},
  "payment": {"usdt": {"network": "ethereum", "address": "0x0123456789abcdef0123456789abcdef01234567"}}
}'
```

- **Postal address** (vo-postal). `buyer.address` is `{lines: [1 to 4], locality, postalCode?, dependentLocality?,
  administrativeArea?}`; its country is `buyer.country`, which an address requires (422 on `buyer.address`). orders
  builds it with `PostalAddress::of()`, so every rule is the library's: a postal code of the wrong shape for the country
  is a 422 on `buyer.address.postalCode` (`EC1A 1BB` for `DE`), any other refusal (no line, more than four non-blank
  lines, a field over 100 characters, a control character) a 422 on `buyer.address`; neither quotes the input. An address
  is personal data: only the `POST` answer shows it (`buyer.address`, the postal code in its national form);
  `GET /orders/{id}` shows `"address": null` and only `"maskedAddress": "***, Musterstadt, 12***, DE"`, the lookup by VAT
  number nothing at all. The create Action's log record (`buyer_address`) and the Elasticsearch document
  (`buyerAddress`, not indexed) carry only the masked form. The column is `buyer_address` (`postal_address`, the
  codec's JSON in a TEXT column).
- **E-invoicing** (vo-einvoicing). `buyer.electronicAddress` is an EN 16931 BT-49 electronic address `<scheme>:<id>`
  (`0088:4000001000005` for a GLN, `EM:<e-mail>`), any EAS scheme of the right shape; `invoiceTypeCode` is BT-3 (`380`
  commercial invoice when absent, `381` credit note …). The `POST` answer shows the electronic address in full;
  `GET /orders/{id}` shows its scheme only (`"EM:***"`, `"0088:***"`), because the identifier is free text under any
  scheme (a name, a phone number or an e-mail fits every one); the lookup by VAT number shows no buyer data at all. The
  invoice type code is in both answers. Columns `buyer_electronic_address`
  (`einv_electronic_address`) and `invoice_type_code` (`einv_invoice_type_code`, default `380` for older orders).
- **USDT payout** (vo-crypto). `{"usdt": {"network": "tron"|"ethereum", "address": …}}`, alone in `payment`.
  orders parses the address with `AddressParser::parse($address, $network)` for the network the buyer named and never
  guesses one: an EVM address on `tron`, a Tron address on `ethereum` or a wrong EIP-55 case is a 422 on
  `payment.usdt.address` that does not quote it. Tron stores its base58 form (the `41…` hex form is accepted), Ethereum
  the EIP-55 form, so a lower-case address comes back mixed case. orders stores it (`payment_tron_address`,
  `payment_evm_address`), sends it in `ProcessPayment` (`tronAddress`, `evmAddress`), billing stores it (`tron_address`,
  `evm_address`) and decides by the amount limit alone, as for a card. A wallet address is public: the `POST` answer and
  `GET /orders/{id}` show it in full (`payment.usdt`); the lookup by VAT number shows no payment. **Safety note:** a well-formed address with a valid checksum proves neither that it belongs
  to the buyer nor that the token is on that network (USDT exists on Tron, Ethereum and others, and an EVM address is
  valid on every EVM chain); a real payout confirms both out of band.

| Package | Value objects | Where |
|---|---|---|
| [vo-base](https://github.com/msstc4php/vo-base) | `CurrencyCode`, `CountryCode`, `EmailAddress`, `Iban`, `Bic` | orders: input, entity, messages; billing: messages, `Payment` |
| [vo-base-bundle](https://github.com/msstc4php/vo-base-bundle) 2.4 | serializer normalizer, route argument resolver, Doctrine type registration (including the `einv_*`, `crypto_*` and `postal_*` types), `codec_providers` | orders, billing (`config/bundles.php`; orders' `msstc4php_vo_base.yaml` adds the vo-documents and vo-postal codecs) |
| [vo-base-doctrine](https://github.com/msstc4php/vo-base-doctrine) | types `vo_email_address`, `vo_iban`, `vo_bic`; the `MoneyAmount` embeddable (minor units + currency) | orders: buyer e-mail, bank account, `Order::total()`; billing: `Payment` amount as `amount_minor_units` + `amount_currency` |
| [vo-organisations](https://github.com/msstc4php/vo-organisations) (+ `-doctrine`) | `EU\VatNumber`, type `org_eu_vat_number` | orders: buyer VAT number, indexed column, `GET /orders/by-vat/{vatNumber}` |
| [vo-documents](https://github.com/msstc4php/vo-documents) (+ `-doctrine`) | `Name\GB\PersonName` (composite, payload `{family, given, latinOverride}`), type `vod_gb_person_name` | orders: buyer contact name, read through `MSSTC4PHP\ValueObject\Documents\Codecs` |
| [vo-gs1](https://github.com/msstc4php/vo-gs1) (+ `-doctrine`) | `Key\Gtin`, type `gs1_gtin` | orders: `order_items.gtin` |
| [vo-identifiers](https://github.com/msstc4php/vo-identifiers) (+ `-doctrine`) | `Publication\Isbn`, type `id_isbn` | orders: `order_items.isbn` |
| [vo-finance](https://github.com/msstc4php/vo-finance) (+ `-doctrine`) | `Card\PaymentCardNumber` (input only, `masked()`), `Reference\CreditorReference`, type `fin_creditor_reference` | orders: card input; billing issues an ISO 11649 reference for an approved bank-account payment, both apps store it |
| [vo-finance](https://github.com/msstc4php/vo-finance) 1.3 (+ `-doctrine` 1.1) | `Banking\Ru\AccountNumber` (`masked()`, `hasValidKeyFor(Bik)`), `Banking\Ru\Bik`, types `fin_ru_account_number`, `fin_ru_bik` | orders: Russian bank details input, columns `payment_ru_account` / `payment_bik`, masked in answers; billing: control-key check, columns `ru_account` / `bik` |
| [vo-postal](https://github.com/msstc4php/vo-postal) 0.1 (+ `-doctrine`) | `PostalAddress` (composite, `masked()`), type `postal_address` | orders: buyer postal address, read through `MSSTC4PHP\ValueObject\Postal\Codecs`; masked in `GET`, logs and the index |
| [vo-einvoicing](https://github.com/msstc4php/vo-einvoicing) 0.1 (+ `-doctrine`) | `En16931\ElectronicAddress`, `En16931\InvoiceTypeCode`, types `einv_electronic_address`, `einv_invoice_type_code` | orders: buyer electronic address, the order's invoice type code |
| [vo-crypto](https://github.com/msstc4php/vo-crypto) 0.1 (+ `-doctrine`) | `AddressParser`, `Tron\Address`, `Evm\Address` (EIP-55), types `crypto_tron_address`, `crypto_evm_address` | orders: USDT payout input and columns, `ProcessPayment`; billing: `Payment` columns |

The four mechanisms of vo-base-bundle in use:

- **Request payload.** The `Input` of the create Action types its fields with the value objects; behind
  `#[MapRequestPayload]` the bundle's normalizer builds them. An invalid value is a 422 that names the property
  (`buyer.vatNumber: This value should be of type string.`) and never the value: orders drops the `{{ value }}` and
  `hint` parameters of each violation, where Symfony and the value object would quote it; the other parameters stay
  (`InputFreeProblemNormalizer`).
- **Doctrine types.** The bundle registers the types of every installed `-doctrine` package; the entities map their
  columns with them, items are their own entity (`order_items`). Migrations `Version20261201060000` in orders and
  billing; the postal and electronic address, invoice type code and USDT columns `Version20261206060000`.
- **Messenger.** `ProcessPayment` carries `CurrencyCode`, `Iban`, `Bic`, the masked card, the Russian `AccountNumber` with its `Bik` and the USDT `Tron\Address` or `Evm\Address`, `PaymentProcessed` the
  `CreditorReference`; the `symfony_serializer` transport writes their canonical strings and the bundle's normalizer
  rebuilds them on the other side. A message without the new fields still decodes (EUR, no instrument), and so does
  one of an orders before the USDT payout. The composite `PostalAddress` goes through its codec in the app's
  serializer (`PostalAddressSerializerTest`); no message carries it.
- **Route arguments.** `GET /orders/by-vat/{vatNumber}` in orders takes an `EU\VatNumber` argument; the bundle's
  resolver builds it from the path, an invalid one is a 404 that does not quote it. The gateway forwards the segment
  as given when it has the shape of a VAT number (two letters, then letters, digits, spaces, `.` or `-`), so a dot
  segment never reaches orders as another path.

Russian bank details and the decline rule. The library only reports the control key of Order 515
(`hasValidKeyFor(Bik): ?bool`, never enforced); declining on it is this showcase's own business rule in billing's
`DeclinePolicy`: a payment whose key is `false` is declined (`declined`, no matter the amount), one whose key is `true`
or `null` (an account outside the scheme, such as a treasury account starting with 0) is approved by the amount limit
alone. orders stores the account and the BIK (`fin_ru_account_number`, `fin_ru_bik`) and sends both in `ProcessPayment`,
as it does the IBAN; the account is never in an answer, the Elasticsearch document, a log or Redis (the gateway keeps
only the HMAC fingerprint of the request and the masked answer). The wrong-key example `40702810238250123017` against
BIK `044525225` differs from the valid `40702810138250123017` in the key digit.

A card number is only ever an `Input` field: the order, the database, the AMQP message, billing, the Elasticsearch
document and every answer hold `masked()` (`411111******1111`). The gateway's idempotency store keeps the request only
as an HMAC-SHA256 fingerprint keyed with `IDEMPOTENCY_FINGERPRINT_KEY` (a plain hash of a body with a card number,
next to the masked card of the stored answer, could be brute-forced). The committed default key is public and only
for this stand: any real deployment sets its own secret of at least 32 characters. The answer it keeps for 24 h is the
full `POST` answer (the buyer's postal address, e-mail, name and electronic address, the masked IBAN, Russian account and
card), stored AES-256-GCM encrypted: the key is HMAC-SHA256 of `IDEMPOTENCY_FINGERPRINT_KEY` over `answer|` and the
client's `Idempotency-Key`, the random 12-byte nonce and the tag are stored with the ciphertext, and the key itself is
never stored, so Redis holds no answer in clear. A replay decrypts and returns the identical answer. An entry that does
not decrypt (tampered or corrupted) answers 503 `idempotency_unavailable` for that key until its 24 h TTL ends, and each
attempt is logged with the HMAC-derived `key_id`; it is never treated as a miss, because the first request already
created the order. Rotating `IDEMPOTENCY_FINGERPRINT_KEY` changes every entry id, so the old entries are simply not
found: a retry with an old key after a rotation creates a new order. Entries of the earlier clear format
(`idempotency_v3_`) are never read again (`idempotency_v4_`). The VAT number of `GET /orders/by-vat/…` is part of the URL, so it
reaches the request logs (`extra.url`) and the spans; it is a public business identifier, which the showcase accepts.
The Elasticsearch document adds the canonical
`currency`, `invoiceTypeCode`, `buyerCountry`, `buyerVatNumber`, the masked `buyerAddress`, `items` (nested) and
`paymentMethod`; the buyer's e-mail, name, electronic address, IBAN and Russian account stay out of the index. An `orders` index created before this mapping maps the new fields dynamically (`items` as an
object, not nested) until `make down`. vo-base and vo-finance need `ext-bcmath`, which the image now installs.
`make demo-traffic` sends the blocks with every third order (with a postal and an electronic address; a bank account, a card, Russian bank details and a USDT payout in turn, every other Russian account with a wrong key, the USDT payouts on Tron and Ethereum in turn) and an invalid VAT
number with every eleventh, and replays a key only with its first body; e2e `value_objects.feature` covers the round
trip.

Rolling out on a running stack: deploy billing before orders. An older billing ignores the new `ProcessPayment` fields
and would record a PLN or JPY amount as EUR; the new billing reads messages of an older orders as EUR without an
instrument. An older billing would also drop the USDT address and record the payment without an instrument.

## SLOs

Each app declares its SLOs with [slo-bundle](https://github.com/msstc4symfony/slo-bundle) (window 30 days):

| SLO | Measured at | Objectives | Strategy (availability, latency) |
|---|---|---|---|
| `gateway.create_order` | route `gateway_create_order` (`POST /orders`) | availability 99.5, latency 200ms / 99 | dedicated, dedicated |
| `billing.process_payment` | `ProcessPaymentHandler` (`ProcessPayment`, billing-worker) | availability 99.9, latency 1s / 99 | existing_series, existing_series |
| `billing.reconcile_payments` | Scheduler task `App\Scheduler\ReconcilePayments::__invoke` (schedule `billing`, billing-scheduler) | availability 99, latency 5s / 99 (also the run deadline) | dedicated, dedicated |
| `billing.sweep_expired_holds` | `SweepExpiredHoldsHandler` of the message `App\Scheduler\SweepExpiredHolds`, marked `#[ScheduledTask]` (hand-built schedule `billing_sweeps`, billing-scheduler; point `message:App\Scheduler\SweepExpiredHolds`) | availability 99, run deadline 10s | dedicated |
| `billing.close_day` | console command `app:billing:close-day` (`App\Console\CloseDayCommand`, point `command:app:billing:close-day`) | availability 99, run deadline 1m | dedicated |
| `orders.create_order` | the create Action `App\Application\Order\Create\Action` | availability 99.9, latency 300ms / 99 | existing_series, dedicated |
| `orders.search_index` | operation in `ElasticaOrderIndex::add()` (`msstc4symfony_slo.operations`) | availability 99, latency 100ms / 99 | dedicated, dedicated |

Every other route and handler carries `#[IgnoreMonitoring(reason)]`. Orders' `CreateOrderController` is one of them:
the `orders.create_order` Action SLO covers it, while `gateway.create_order` also catches the 422 and 5xx answers that
never reach the Action. `ReconcilePayments` has nothing to reconcile: it fails while the Redis key
`showcase:billing:reconcile:fail` exists (`docker compose exec redis redis-cli -n 4 set showcase:billing:reconcile:fail 1`,
`del` to heal), which turns its runs into bad availability events; `SweepExpiredHolds` is a no-op that always succeeds. `app:billing:close-day` stands for a job run by
cron or a Kubernetes CronJob: a run is measured when the command is the top-level command and standard input is not a
terminal (`docker compose exec -T billing-scheduler php bin/console app:billing:close-day`, add `--fail` for a bad
run; `docker compose exec` without `-T` allocates a TTY and is not measured). The generation selector is
`{application: showcase, components: [<app>]}`, so each app generates its own set into
`apps/<app>/infrastructure/observability/`:

| File | Loaded as |
|---|---|
| `prometheus/slo-recording.rules.yml`, `prometheus/slo-alerts.rules.yml` | Prometheus `rule_files`, mounted at `/etc/prometheus/slo/<app>/` |
| `grafana/dashboards/slo-*.json` (7 per app) | Grafana provider `slo` (`docker/observability/grafana/provisioning/dashboards/dashboards.yaml`), mounted at `/var/lib/grafana/slo/<app>/`, folder "SLO" |
| `grafana/provisioning/dashboards/slo.yaml` | committed, **not mounted** (see below) |
| `alertmanager/slo-alertmanager-routes.yml` | the routes and inhibit rules pasted into `docker/observability/alertmanager.yml` (see [SLO alerts](#slo-alerts)) |
| `alertmanager/slo-alertmanager.yml` | committed, not mounted: the full config with empty receivers, checked by `amtool` |

After changing an SLO or updating slo-bundle, run `make slo-generate` and commit the result. `make check` ends with
`make slo-check`: `slo:validate`, `slo:coverage` and `slo:generate --check` per app (stale files fail it), then
`make promtool`, which runs `promtool check config` on `prometheus.yml` with the same mounts as compose, and so checks
every rule file it lists, then `amtool check-config` on the assembled `alertmanager.yml` and on each app's full `slo-alertmanager.yml`. `promtool` and `amtool` run in Docker; `slo-generate` and `slo-check` also run the host `php` (a local
PHP 8.4 with the app extensions: redis, amqp, intl, pdo_pgsql), unlike the Docker-based targets.

The generated `slo.yaml` points its provider at `/var/lib/grafana/dashboards`, a fixed path that is already the
directory of the showcase provider. Two providers on one directory provision every dashboard twice, so the showcase
declares its own `slo` provider on `/var/lib/grafana/slo` instead; Grafana's file provider reads the per-app
subdirectories. The dashboard uids and titles include the component (`SLO: HTTP Routes (showcase: orders)`), so the three
apps' 21 dashboards do not collide although they share `application="showcase"`.

Prometheus keeps 61 days (`--storage.tsdb.retention.time=61d` in `compose.yaml`): retention must be at least the longest
SLO window plus one hour, and here it also holds the backfilled history. With less, `slo:window:coverage_ratio` never
reaches 1, the SLOs stay in warming up and the ticket alerts never fire.

A fresh stack would need 30 days of uptime before a ticket alert can fire, so the one-shot service `prometheus-backfill`
writes 60 days of raw `orders.search_index` availability counters into the empty TSDB before Prometheus starts:
`app:slo:backfill` of orders prints them as OpenMetrics (2 events per minute, 0.2 % bad, 3 % bad in the last 4 days;
labels read from the generated recording rules, plus `instance="backfill"`), and `promtool tsdb create-blocks-from
openmetrics` turns them into blocks. The SLO is then covered from the start and its `ticket` alert fires. The same
service then backfills what that objective's recording rules record over the history, so its dashboards show the 60
days too: a throwaway Prometheus on the staged blocks evaluates each rule as a range query on its group's interval
(`app:slo:backfill-recorded`), and the results become blocks the same way. A rule that reads another rule's record
(`slo:error_budget:remaining` reads `slo:sli:ratio`) runs in a second pass, after a restart of the throwaway
Prometheus has loaded the first pass's blocks. Only that objective's rules are backfilled; the other SLOs' recorded
series begin at the stack's start. A second `make up` leaves a non-empty TSDB untouched (`prometheus-backfill:
skipped`); `make down` drops the volume, and is needed after a revision change of the SLO for the history to carry the
new revision.

The 30-day recording rules are evaluated every 5 minutes (group `slo-<name>-window`), the
short-window rules and the alerts every minute (group `slo-<name>`).
Each scheduled task also has `SloScheduledTaskNotRunning` (severity `ticket`, group `slo-<name>-not-running`, every
minute), which fires when the task has not started for longer than its stopped-after interval, read from the gauge
`symfony_slo_scheduled_task_last_started_timestamp_seconds{task}`: `6m` for `ReconcilePayments` (derived from its
15-second period), `5m` for `SweepExpiredHolds` (declared: a hand-built schedule is not read at compile time, so the
interval is never derived) and `25h` for `app:billing:close-day` (declared, `#[Slo(stoppedAfter: '25h')]`: a command has no
schedule to derive it from). The close-day command runs only when e2e or you run it, so on a stack older than 25 hours
without a run its `never_started` / `stale` alert fires and reaches `slo-ticket`.

### SLO alerts

Prometheus sends its alerts to Alertmanager (`alertmanager:9093`). The showcase does what an application would do with
slo-bundle's `slo-alertmanager-routes.yml`: paste it into its own config. `docker/observability/alertmanager.base.yml`
holds the showcase part (root receiver `null`, receivers `slo-page` and `slo-ticket` as webhooks to `alert-recorder`,
`group_wait` 5s, `group_interval` 10s, `repeat_interval` 1h); `make slo-generate` runs
`docker/observability/assemble-alertmanager.php`, which appends the fragment's `routes` under `route` and its
`inhibit_rules`, and writes `docker/observability/alertmanager.yml` (committed, do not edit). The three apps share
`application: showcase`, so their fragments are identical and pasted once; the assembler refuses to run when they
differ. `make slo-check` fails when `alertmanager.yml` is stale. Alertmanager reads the file only at start, and
`make up` does not recreate it for a changed file: after `make slo-generate`, run `docker compose restart alertmanager`
(or `curl -XPOST localhost:9093/-/reload`).

`alert-recorder` (`docker/alert-recorder/recorder.php`) stores every webhook notification: `GET /` returns them as a
JSON list, oldest first, each `{"receivedAt", "receiver", "payload"}` with the Alertmanager body as `payload`;
`DELETE /` forgets them (for manual debugging; e2e never resets it). Inside the compose network: `curl http://alert-recorder:8080/`.

`e2e/features/alerting.feature` proves the path end to end: the backfilled slow burn of `orders.search_index` reaches
`slo-ticket`; stopping Elasticsearch (`@chaos`) burns it fast enough to reach `slo-page`, and Alertmanager then shows
the ticket inhibited by the page. Run it on a stack younger than about 6 hours (`make down` first otherwise): the
ticket resolves once `rate6h` no longer sees the history.

## How bundle releases flow

1. A bundle tags a release (`vX.Y.Z`).
2. The `bundle-updates` workflow (daily at 06:00 UTC, or run by hand) runs `composer update 'msstc4symfony/*'
   'symfony/*' --with-dependencies` in the three apps and in `e2e` (bundle releases, Symfony patch and security
   releases, within the constraints) and commits the result to the `bundle-updates` branch. Other vendors are left
   out on purpose: they would reach `main` without anyone reviewing them; update them by hand. Dependabot is not
   used: it may not open pull requests
   here. Docker images (`docker/php/Dockerfile`, `compose.yaml`, checked by `make image-pins`) and the actions are
   bumped by hand; Dependabot alerts are on and name a vulnerable dependency.
3. The same run gates that commit with `quality` (PHPStan and PHPUnit per app) and `e2e` (the full stack plus
   Behat, chaos included), called as reusable workflows.
4. When both pass, the run fast-forwards `main` to the commit and deletes the branch. Otherwise the branch stays
   and the run fails; its summary names the update and the failed gate.

`quality` also gates the SLO definitions: `slo:validate`, `slo:coverage` and `slo:generate --check` per app, and
`promtool` on every rule file, the staleness check of `alertmanager.yml` and `amtool`. A slo-bundle release that changes the generated output therefore fails `quality` on the
`bundle-updates` branch. That is intended: run `make slo-generate`, commit and push to that branch.

No pull request is involved: GitHub Actions may not open pull requests in this organisation. A push made with
`GITHUB_TOKEN` does not start the `main` push workflows; the gate has already run on that exact commit.

Each app requires a bundle at the release it relies on, a minor or a patch (see the `require` of each
`apps/*/composer.json`; `bump-after-update` moves these floors with every update), so every later release of the
same major is picked up by that run. A major release goes through an rc tag first (`vX.0.0-rc.N`) and gets its final tag only after
e2e is green here: until then the app requires it as `^X.0@rc` (logic-bundle 2.0.0 went this way), and the final
tag replaces that with `^X.0`.

A bug found here is fixed in the bundle's own repository, with a test and a patch release, and is
never patched in this repository.

## Development

```bash
docker compose up -d postgres   # app tests use the *_test databases
make check                      # PHPStan + PHPUnit per app, PHPStan for e2e, cs-fixer, Rector, SLO gates + promtool (Docker)
make fix                        # Rector, then cs-fixer
```

## Security notes

This is a local stand. Grafana grants anonymous Admin access, RabbitMQ uses `guest/guest`, and
Loki has no authentication; Loki's port is not published. Alloy and Prometheus reach Docker only
through `docker-proxy` (read-only container endpoints). The `e2e` container mounts the docker socket
itself for the `@chaos` scenarios — a read-only mount does not limit the Docker API, so do not run
the e2e profile on a shared host.
