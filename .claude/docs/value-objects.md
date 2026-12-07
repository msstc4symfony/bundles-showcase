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
  `.env`/`.env.test`/compose); префикс `idempotency_v4_` (v4: зашифрованный ответ), старые v2/v3-записи не читаются.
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

## Почтовый адрес, e-invoicing, USDT (vo-postal / vo-einvoicing / vo-crypto 0.1, vo-base-bundle 2.4)

- `buyer.address` — **не** VO в `Input`: форма запроса `{lines, locality, postalCode?, …}` без страны (страна —
  `buyer.country`), а кодек `PostalAddressCodec` ждёт `{country, line1..line4, …}`. Поэтому `AddressInput` (строки) +
  `BuyerInput::validateAddress()` (Callback) строит `PostalAddress::of()` и ловит исключения библиотеки:
  `InvalidPostalCodeException` → `buyer.address.postalCode`, `InvalidPostalAddressException` → `buyer.address`. Свои
  Count/Length не ставить: библиотека выбрасывает пустые строки до подсчёта (5 строк с одной пустой — валидно).
- `Postal\Codecs` в `codec_providers` нужен сериализатору (`PostalAddressSerializerTest`), не запросу и не Messenger:
  ни одно сообщение адрес не несёт. Doctrine-тип `postal_address` берёт кодек сам (TEXT с JSON кодека).
- `Buyer` (embeddable) отказывает адресу другой страны (`InvalidArgumentException`); гидратация конструктор не зовёт.
- Маскирование: POST — полный адрес (`buyer.address`, `postalCode` = `code()`, национальная форма) + `maskedAddress`;
  `GET /orders/{id}` (`OrderView::withoutContact`) — `address: null`, `maskedAddress`; by-vat — ничего (сознательно
  строже брифа); лог Action — `buyer_address` (masked) в `OutputLogBuilder`; ES — `buyerAddress` (masked, `index: false`).
- **Redis gateway**: запрос — только HMAC; ответ POST (адрес, e-mail, имя) хранится зашифрованным AES-256-GCM
  (`IdempotencyStore::encrypt/decrypt`): ключ = HMAC-SHA256(`IDEMPOTENCY_FINGERPRINT_KEY`, `'answer|' . <Idempotency-Key>`),
  не хранится; base64(nonce 12 . tag 16 . ciphertext), AAD = fingerprint запроса. Нерасшифровываемая запись — 503
  `idempotency_unavailable` + error-лог, **не** промах (иначе повторный заказ). Префикс `idempotency_v4_`, v3 (ответ
  открытым текстом) не читается. ext-openssl: в официальном образе php вкомпилирован (Dockerfile проверяет), в CI
  добавлен в `extensions`.
- `ElectronicAddress` не `Maskable`, а идентификатор — свободный текст под любой схемой (имя, телефон, почта проходят
  `0088:`/`9930:`). Поэтому `Buyer::maskedElectronicAddress()` всегда `<scheme>:***` (GET /orders/{id}); целиком — только
  в ответе POST. Allowlist схем пробовали и отказались (review M1/M2: обход свободным текстом, схемы ИП с персональными
  номерами). В ES не попадает.
- `invoiceTypeCode`: колонка NOT NULL DEFAULT '380' (маппинг `options: ['default' => '380']`), отсутствие в запросе → 380.
- USDT: `UsdtNetwork` (enum `tron|ethereum` → `Network::Tron|Evm`), сеть называет клиент, `AddressParser::tryParse()` в
  Callback `UsdtInput` (422 `payment.usdt.address`, без эха), неизвестная сеть — ошибка денормализации enum
  (`payment.usdt.network`, «unexpected type», без значения). Две колонки (`payment_tron_address VARCHAR(34)`,
  `payment_evm_address VARCHAR(42)`; billing `tron_address`, `evm_address`) и два поля `ProcessPayment` (`tronAddress`,
  `evmAddress`): union-тип в сообщении нормализатор не восстановит.
- Тестовые адреса — производные, не кошельки: 20 байт `0123456789abcdef0123456789abcdef01234567` → Tron
  `TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe` (hex-ввод `41…` тоже принимается), EVM `0x0123456789abcDEF0123456789abCDef01234567`.
  Почтовый адрес — `Musterstraße 1, 12345 Musterstadt`, GLN `4000001000005` (вычислен по mod 10).
- Миграции `Version20261206060000` (orders, billing). Проверка соответствия маппингу без Postgres: объявления колонок
  через `Type::getSQLDeclaration()` с `PostgreSQLPlatform` (SchemaTool без БД не работает — лезет в соединение).

## Тесты без Postgres

Интеграционные тесты orders/billing, которым нужна БД, локально можно прогнать на SQLite:
`DATABASE_URL=sqlite:///$TMPDIR/x.sqlite php bin/console doctrine:schema:create --env=test` и тот же `DATABASE_URL`
для `vendor/bin/phpunit` (миграции — Postgres-SQL, поэтому `schema:create`, а не `migrate`). Это не замена CI на Postgres.
- `BuyerInput`/`UsdtInput` разбирают адрес один раз в конструкторе (приватное readonly-поле с результатом или отказом
  библиотеки); Callback и Action читают его. Ленивое заполнение readonly PHPStan запрещает
  (`property.readOnlyAssignNotInConstructor`).
- e2e получил PHPUnit (`e2e/tests`, `make check` и CI-джоб e2e): `DemoOrderDetailsTest` держит ротацию demo-traffic и
  пятизначный немецкий индекс.
- Локи пересобраны Composer 2.11.3 (phar с GitHub release, sha256 сверен с digest ассета): `published-time` и
  `plugin-api-version` 2.11.0 пишет сам composer, ручное восстановление больше не нужно.
