# Value objects (msstc4php vo-*) в showcase

Пользовательское описание — раздел «Value objects» корневого `README.md`. Здесь — то, что не видно из кода сразу.

## Где что

- **orders**: все пакеты (`vo-base`, `vo-base-bundle` 2.x, `vo-base-doctrine`, gs1/identifiers/documents/finance/
  organisations + их `-doctrine`). **billing**: только `vo-base`, `vo-base-bundle`, `vo-base-doctrine`, `vo-finance`
  (+`-doctrine`) — ему нужны деньги, IBAN/BIC и `CreditorReference`. **gateway**: ничего, чистый прокси
  (`GET /orders/by-vat/{vatNumber}` передаёт сегмент через `rawurlencode`, валидирует orders).
- Деньги: в vo-base нет класса Money. «Money» здесь — `MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount`
  (vo-base-doctrine, minor units + `CurrencyCode`). В orders колонка `amount INT` сохранена (обратная совместимость),
  рядом `currency VARCHAR(3)`, `Order::total()` собирает `MoneyAmount`. В billing `Payment` хранит embeddable
  (`amount_minor_units BIGINT`, `amount_currency`), старая `amount` перенесена миграцией и удалена.
- Embeddables `Buyer` и `PaymentInstrument` лежат в `App\Entity` (маппинг Doctrine смотрит только туда); «нет
  покупателя/инструмента» = embeddable со всеми null, наружу `Order::buyer()`/`payment()` отдают null.
- `fin_*` тип используется для `CreditorReference` (ISO 11649), который billing выдаёт для одобренной оплаты по IBAN: тело =
  последние 21 hex-символ order id (UUID v7, хвост случайный). Тип `fin_payment_card_number` **не** используется
  сознательно: PAN не хранится нигде, только `masked()`.

## Грабли, найденные при внедрении

- **422 эхом возвращал значение.** Symfony кладёт отклонённое значение в `parameters` нарушения (`{{ value }}`), а
  `RequestPayloadValueResolver` — сообщение VO в `parameters.hint` (`canUseMessageForUser` у нормализатора бандла true),
  а сообщения vo-base цитируют ввод (`Value "x@" is not a valid e-mail address.`). Решение —
  `App\Infrastructure\InputFreeProblemNormalizer` (декоратор `serializer.normalizer.problem`, вычищает `parameters` и
  `hint`). Декоратор обязан быть `SerializerAwareInterface` и пробрасывать сериализатор внутрь, иначе
  `ProblemNormalizer` молча теряет весь список `violations`.
- **`list<ItemInput>` не денормализовался** (items приходили массивами) без `phpstan/phpdoc-parser` **и**
  `phpdocumentor/type-resolver`: FrameworkBundle регистрирует `property_info.phpstan_extractor` только при обоих.
  Оба добавлены в orders.
- **billing: `MoneyAmount` «not found in the chain configured namespaces».** Бандл регистрирует типы, но не маппинги
  embeddables: в `config/packages/doctrine.yaml` billing добавлен маппинг `VoBaseMoney` на
  `vendor/msstc4php/vo-base-doctrine/src/Orm/Embeddable`.
- **`ext-bcmath`** обязателен для vo-base и vo-finance: добавлен в `docker/php/Dockerfile` и в `extensions` CI.
- Ошибка денормализации (неверный VO) обрывает обработку до валидатора: в 422 только ошибки типов, проверки
  `Assert\IsTrue` (`items[0].oneProduct`, `payment.oneInstrument`) и `Callback` на `currency` появятся только когда все VO валидны.
- Валюты без ISO minor units (исторические `XEU`, `BEC` …) отвергает `MoneyAmount`; `Input::validateCurrency()` (violation на `currency`) превращает
  это в 422 вместо 500.
- Composer 2.10 (локальный) при `require` выкидывает `published-time` из lock-файла; в lock вернули значения из HEAD
  для неизменённых пакетов (у новых msstc4php-пакетов поля нет — его допишет composer 2.11 при следующем `update`).
- Индекс ES, созданный до новой схемы, получит `items` как object (dynamic mapping), не nested — до `make down`.

## Приватность ответов (fix round 1)

- IBAN в ответах API только `maskedIban` (последние 4), как карта; в БД и в AMQP (billing) — полный.
- `GET /orders/by-vat/{vatNumber}` отдаёт `OrderSummaryView` (`id, status, amount, currency, createdAt`): VAT публичен,
  иначе это IDOR на e-mail/имя/IBAN. Позиции не читаются, N+1 по items нет.
- gateway: ключ и тело запроса в Redis — только `hash_hmac('sha256', …, IDEMPOTENCY_FINGERPRINT_KEY)` (≥ 32 символов,
  `.env`/`.env.test`/compose); префикс `idempotency_v3_`, старые v2-записи с голым sha256 не читаются.
- Маршрут gateway by-vat с requirement `[A-Za-z]{2}[A-Za-z0-9 .\-]{2,30}`: без него `..` превращался в `GET /orders/`.
- 422: декоратор вычищает только `hint` и `{{ value }}`, остальные `parameters` остаются.
- Порог отказа billing (`BILLING_DECLINE_ABOVE`) — в minor units валюты заказа.
- Выкатка: сначала billing, потом orders (старый billing проигнорирует `currency` и запишет PLN как EUR).

## Российские реквизиты (ru-bank)

- Третья форма `payment`: `{ruAccount, bik}` (vo-finance 1.3 `Banking\Ru\AccountNumber`/`Bik`, типы vo-finance-doctrine 1.1
  `fin_ru_account_number`/`fin_ru_bik`). `PaymentInput::hasOneInstrument()` — ровно одна из трёх форм, `bik` без `ruAccount` и
  наоборот — `payment.oneInstrument`.
- В ответах `maskedRuAccount` (`AccountNumber::masked()`) + `bik` (публичный); в ES-документ не попадает ни счёт, ни БИК.
  Счёт целиком — в БД orders/billing и в `ProcessPayment` (как IBAN): billing сверяет ключ.
- `hasValidKeyFor()` только сообщает; решение отказывать при `false` — бизнес-правило showcase (`DeclinePolicy`), при `true`/`null`
  (казначейский счёт, первая цифра 0, или буква в 6-й позиции) решает только лимит суммы.
- Примеры из тестов vo-finance: `40702810138250123017`+`044525225` — ключ верный, `40702810238250123017` — неверный,
  `03100643000000017300` — казначейский (`null`).
- Колонки: orders `payment_ru_account VARCHAR(20)`, `payment_bik VARCHAR(9)`; billing `ru_account`, `bik` (миграции `Version20261201120000`).
- Выкатка: billing раньше orders; старый billing игнорирует новые поля и одобрил бы неверный ключ.

## Тесты без Postgres

Интеграционные тесты orders/billing, которым нужна БД, локально можно прогнать на SQLite:
`DATABASE_URL=sqlite:///$TMPDIR/x.sqlite php bin/console doctrine:schema:create --env=test` и тот же `DATABASE_URL`
для `vendor/bin/phpunit` (миграции — Postgres-SQL, поэтому `schema:create`, а не `migrate`). Это не замена CI на Postgres.
