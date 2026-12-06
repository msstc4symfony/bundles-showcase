<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\ProcessPayment;
use App\Tests\Support\RecordingOrderIndex;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class CreateOrderControllerTest extends WebTestCase
{
    public function testCreatesPendingOrderAndRequestsPayment(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000]);

        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('pending', $body['status'] ?? null);
        self::assertSame(5000, $body['amount'] ?? null);
        self::assertIsString($body['id'] ?? null);

        $transport = self::getContainer()->get('messenger.transport.process_payment');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = $transport->getSent();
        self::assertCount(1, $sent);
        self::assertEquals(new ProcessPayment($body['id'], 5000), $sent[0]->getMessage());
        self::assertSame([$body['id']], $this->searchIndex()->added);
    }

    public function testCreatesAnOrderWithBuyerItemsAndABankAccount(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 1999,
            'currency' => 'PLN',
            'buyer' => [
                'email' => 'buyer@example.com',
                'country' => 'PL',
                'vatNumber' => 'pl 123-456-78-90',
                'contactName' => ['family' => "O'Brien", 'given' => 'Siân'],
            ],
            'items' => [['gtin' => '4006381333931', 'quantity' => 2], ['isbn' => '978-0-306-40615-7', 'quantity' => 1]],
            'payment' => ['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX'],
        ]);

        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsString($body['id'] ?? null);
        self::assertSame([
            'id' => $body['id'],
            'status' => 'pending',
            'amount' => 1999,
            'currency' => 'PLN',
            'invoiceTypeCode' => '380',
            'buyer' => [
                'email' => 'buyer@example.com',
                'country' => 'PL',
                'vatNumber' => 'PL1234567890',
                'contactName' => ['family' => "O'Brien", 'given' => 'Siân', 'latin' => 'OBRIEN<<SIAN'],
                'address' => null,
                'maskedAddress' => null,
                'electronicAddress' => null,
            ],
            'items' => [
                ['gtin' => '4006381333931', 'isbn' => null, 'quantity' => 2],
                ['gtin' => null, 'isbn' => '9780306406157', 'quantity' => 1],
            ],
            'payment' => ['method' => 'bank_account', 'maskedIban' => '******************3000', 'bic' => 'COBADEFFXXX', 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => null, 'usdt' => null, 'reference' => null],
        ], $body);

        $sent = $this->sentPayments();
        self::assertCount(1, $sent);
        self::assertEquals(
            new ProcessPayment($body['id'], 1999, CurrencyCode::PLN, Iban::from('DE89370400440532013000'), Bic::from('COBADEFFXXX')),
            $sent[0],
        );
    }

    public function testACardNumberIsOnlyKeptMasked(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000, 'payment' => ['cardNumber' => '4111 1111 1111 1111']]);

        self::assertResponseStatusCodeSame(201);
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('4111111111111111', $content);
        self::assertStringNotContainsString('4111 1111 1111 1111', $content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(['method' => 'card', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => '411111******1111', 'usdt' => null, 'reference' => null], $body['payment'] ?? null);

        $sent = $this->sentPayments();
        self::assertCount(1, $sent);
        self::assertInstanceOf(ProcessPayment::class, $sent[0]);
        self::assertSame('411111******1111', $sent[0]->maskedCard);
    }

    public function testRussianBankDetailsAreShownMaskedAndSentToBillingInClear(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000, 'currency' => 'RUB', 'payment' => ['ruAccount' => '40702810138250123017', 'bik' => '044525225']]);

        self::assertResponseStatusCodeSame(201);
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('40702810138250123017', $content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsString($body['id'] ?? null);
        self::assertSame(
            ['method' => 'ru_bank_account', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => '40**************3017', 'bik' => '044525225', 'maskedCard' => null, 'usdt' => null, 'reference' => null],
            $body['payment'] ?? null,
        );

        $sent = $this->sentPayments();
        self::assertCount(1, $sent);
        self::assertEquals(
            new ProcessPayment($body['id'], 5000, CurrencyCode::RUB, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225')),
            $sent[0],
        );
    }

    public function testThePostalAddressElectronicAddressAndInvoiceTypeCodeComeBackToTheSender(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 5000,
            'invoiceTypeCode' => '381',
            'buyer' => [
                'country' => 'DE',
                'address' => [
                    'lines' => ['Musterstraße 1', '  ', 'Hinterhaus'],
                    'locality' => 'Musterstadt',
                    'postalCode' => ' 12345 ',
                    'administrativeArea' => 'Musterland',
                ],
                'electronicAddress' => 'em:buyer@example.com',
            ],
        ]);

        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('381', $body['invoiceTypeCode'] ?? null);
        self::assertSame([
            'email' => null,
            'country' => 'DE',
            'vatNumber' => null,
            'contactName' => null,
            'address' => [
                'lines' => ['Musterstraße 1', 'Hinterhaus'],
                'locality' => 'Musterstadt',
                'postalCode' => '12345',
                'dependentLocality' => null,
                'administrativeArea' => 'Musterland',
            ],
            'maskedAddress' => '***, Musterstadt, Musterland, 12***, DE',
            'electronicAddress' => 'EM:buyer@example.com',
        ], $body['buyer'] ?? null);
    }

    public function testAnOrderWithoutAnInvoiceTypeCodeIsACommercialInvoice(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000]);

        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('380', $body['invoiceTypeCode'] ?? null);
    }

    /**
     * The address is public: it comes back in full, in the canonical form of its network, and goes to billing.
     *
     * @param array{network: string, address: string} $usdt
     */
    #[DataProvider('usdtPayouts')]
    public function testAUsdtPayoutIsStoredInTheCanonicalFormOfItsNetwork(array $usdt, string $canonical, ?TronAddress $tron, ?EvmAddress $evm): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000, 'currency' => 'USD', 'payment' => ['usdt' => $usdt]]);

        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsString($body['id'] ?? null);
        self::assertSame(
            ['method' => 'usdt', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => null, 'usdt' => ['network' => $usdt['network'], 'address' => $canonical], 'reference' => null],
            $body['payment'] ?? null,
        );

        $sent = $this->sentPayments();
        self::assertCount(1, $sent);
        self::assertEquals(new ProcessPayment($body['id'], 5000, CurrencyCode::USD, tronAddress: $tron, evmAddress: $evm), $sent[0]);
    }

    /**
     * Derived addresses, not wallets: the 20 bytes 0123456789abcdef0123456789abcdef01234567, as a Tron address (base58
     * of 0x41 and the bytes, or its hex form) and as an EVM address sent lower case and answered in EIP-55 case.
     *
     * @return iterable<string, array{array{network: string, address: string}, string, TronAddress|null, EvmAddress|null}>
     */
    public static function usdtPayouts(): iterable
    {
        $tron = 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe';
        $evm = '0x0123456789abcDEF0123456789abCDef01234567';

        yield 'Tron' => [['network' => 'tron', 'address' => $tron], $tron, TronAddress::from($tron), null];
        yield 'Tron, hex form' => [['network' => 'tron', 'address' => '410123456789abcdef0123456789abcdef01234567'], $tron, TronAddress::from($tron), null];
        yield 'Ethereum, lower case' => [['network' => 'ethereum', 'address' => strtolower($evm)], $evm, null, EvmAddress::from($evm)];
        yield 'Ethereum, EIP-55' => [['network' => 'ethereum', 'address' => $evm], $evm, null, EvmAddress::from($evm)];
    }

    /**
     * vo-postal drops a blank line, so five lines with one blank are four: accepted, as the library accepts them.
     */
    public function testAnAddressTheLibraryAcceptsIsNotRefused(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000, 'buyer' => ['country' => 'FR', 'address' => [
            'lines' => ['Line 1', 'Line 2', '', 'Line 3', 'Line 4'],
            'locality' => 'Exempleville',
        ]]]);

        self::assertResponseStatusCodeSame(201);
    }

    /**
     * The value is in the payload; neither it nor any part of it may come back.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidValueObjects')]
    public function testAnInvalidValueObjectIsUnprocessableWithoutEchoingIt(array $payload, string $propertyPath, string $secret): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000] + $payload);

        self::assertResponseStatusCodeSame(422);
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString($secret, $content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['violations'] ?? null);
        self::assertContains($propertyPath, array_column($body['violations'], 'propertyPath'));
        self::assertSame([], $this->sentPayments());
        self::assertSame([], $this->searchIndex()->added);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidValueObjects(): iterable
    {
        yield 'VAT number' => [['buyer' => ['vatNumber' => 'DE12345']], 'buyer.vatNumber', 'DE12345'];
        yield 'e-mail' => [['buyer' => ['email' => 'not-an-address']], 'buyer.email', 'not-an-address'];
        yield 'country' => [['buyer' => ['country' => 'QQ']], 'buyer.country', 'QQ'];
        yield 'contact name' => [['buyer' => ['contactName' => ['family' => 'Sm1th']]], 'buyer.contactName', 'Sm1th'];
        yield 'currency' => [['currency' => 'XQZ'], 'currency', 'XQZ'];
        yield 'GTIN' => [['items' => [['gtin' => '4006381333932', 'quantity' => 1]]], 'items[0].gtin', '4006381333932'];
        yield 'ISBN' => [['items' => [['isbn' => '9780306406158', 'quantity' => 1]]], 'items[0].isbn', '9780306406158'];
        yield 'IBAN' => [['payment' => ['iban' => 'DE89370400440532013001']], 'payment.iban', 'DE89370400440532013001'];
        yield 'BIC' => [['payment' => ['iban' => 'DE89370400440532013000', 'bic' => 'COBAD']], 'payment.bic', 'COBAD'];
        yield 'Russian account number' => [['payment' => ['ruAccount' => '4070281013825012301', 'bik' => '044525225']], 'payment.ruAccount', '4070281013825012301'];
        yield 'BIK' => [['payment' => ['ruAccount' => '40702810138250123017', 'bik' => '04452522']], 'payment.bik', '04452522'];
        yield 'card number' => [['payment' => ['cardNumber' => '4111111111111112']], 'payment.cardNumber', '4111111111111112'];
        yield 'postal code of another country' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => ['Musterstraße 1'], 'locality' => 'Musterstadt', 'postalCode' => 'EC1A 1BB']]], 'buyer.address.postalCode', 'EC1A'];
        yield 'postal code shape' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => ['Musterstraße 1'], 'locality' => 'Musterstadt', 'postalCode' => '123456']]], 'buyer.address.postalCode', '123456'];
        yield 'address line with a control character' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => ["Muster\u{7}gasse 1"], 'locality' => 'Musterstadt']]], 'buyer.address', 'gasse'];
        yield 'address with five lines' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => ['Lineone', 'Linetwo', 'Linethree', 'Linefour', 'Linefive'], 'locality' => 'Musterstadt']]], 'buyer.address', 'Linefive'];
        yield 'address without a locality' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => ['Musterstraße 1']]]], 'buyer.address', 'Musterstra'];
        yield 'address line of another type' => [['buyer' => ['country' => 'DE', 'address' => ['lines' => [12345678], 'locality' => 'Musterstadt']]], 'buyer.address.lines[0]', '12345678'];
        yield 'electronic address' => [['buyer' => ['electronicAddress' => 'buyer-at-example.com']], 'buyer.electronicAddress', 'buyer-at-example'];
        yield 'invoice type code' => [['invoiceTypeCode' => '38O1'], 'invoiceTypeCode', '38O1'];
        yield 'EVM address on Tron' => [['payment' => ['usdt' => ['network' => 'tron', 'address' => '0x0123456789abcdef0123456789abcdef01234567']]], 'payment.usdt.address', '0123456789abcdef'];
        yield 'Tron address on Ethereum' => [['payment' => ['usdt' => ['network' => 'ethereum', 'address' => 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe']]], 'payment.usdt.address', 'TA5Dvvvm'];
        yield 'EVM address with a wrong EIP-55 case' => [['payment' => ['usdt' => ['network' => 'ethereum', 'address' => '0x0123456789abcDEF0123456789abCDef0123456A']]], 'payment.usdt.address', '0123456A'];
        yield 'unknown network' => [['payment' => ['usdt' => ['network' => 'bitcoin-zz', 'address' => 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe']]], 'payment.usdt.network', 'bitcoin-zz'];
    }

    public function testAViolationKeepsItsParametersExceptTheRejectedValue(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 0, 'buyer' => ['email' => 'not-an-address']]);
        self::assertResponseStatusCodeSame(422);
        $typeViolation = $this->violations($client->getResponse()->getContent())['buyer.email'] ?? null;

        $client->jsonRequest('POST', '/orders', ['amount' => 0]);
        self::assertResponseStatusCodeSame(422);
        $amountViolation = $this->violations($client->getResponse()->getContent())['amount'] ?? null;

        self::assertIsArray($typeViolation);
        self::assertSame(['{{ type }}' => 'string'], $typeViolation['parameters'] ?? null);
        self::assertArrayNotHasKey('hint', $typeViolation);
        self::assertIsArray($amountViolation);
        self::assertIsArray($amountViolation['parameters'] ?? null);
        self::assertArrayHasKey('{{ compared_value }}', $amountViolation['parameters']);
        self::assertArrayNotHasKey('{{ value }}', $amountViolation['parameters']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[TestWith([['items' => [['gtin' => '4006381333931', 'isbn' => '9780306406157', 'quantity' => 1]]], 'items[0].oneProduct'])]
    #[TestWith([['items' => [['quantity' => 1]]], 'items[0].oneProduct'])]
    #[TestWith([['items' => [['gtin' => '4006381333931', 'quantity' => 0]]], 'items[0].quantity'])]
    #[TestWith([['payment' => ['iban' => 'DE89370400440532013000', 'cardNumber' => '4111111111111111']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['bic' => 'COBADEFFXXX', 'cardNumber' => '4111111111111111']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['ruAccount' => '40702810138250123017']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['bik' => '044525225']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['iban' => 'DE89370400440532013000', 'ruAccount' => '40702810138250123017', 'bik' => '044525225']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['ruAccount' => '40702810138250123017', 'bik' => '044525225', 'cardNumber' => '4111111111111111']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['ruAccount' => '40702810138250123017', 'bik' => '044525225', 'bic' => 'COBADEFFXXX']], 'payment.oneInstrument'])]
    #[TestWith([['payment' => []], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['iban' => 'DE89370400440532013000', 'usdt' => ['network' => 'tron', 'address' => 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe']]], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['bik' => '044525225', 'usdt' => ['network' => 'tron', 'address' => 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe']]], 'payment.oneInstrument'])]
    #[TestWith([['payment' => ['usdt' => ['address' => 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe']]], 'payment.usdt.network'])]
    #[TestWith([['payment' => ['usdt' => ['network' => 'tron']]], 'payment.usdt.address'])]
    #[TestWith([['buyer' => ['address' => ['lines' => ['Musterstraße 1'], 'locality' => 'Musterstadt']]], 'buyer.address'])]
    #[TestWith([['currency' => 'XEU'], 'currency'])]
    public function testAnIncompleteBlockIsUnprocessable(array $payload, string $propertyPath): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 5000] + $payload);

        self::assertResponseStatusCodeSame(422);
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('4111111111111111', $content);
        self::assertStringNotContainsString('40702810138250123017', $content);
        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['violations'] ?? null);
        self::assertContains($propertyPath, array_column($body['violations'], 'propertyPath'));
        self::assertSame([], $this->sentPayments());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[TestWith([['amount' => 0]])]
    #[TestWith([['amount' => -5]])]
    #[TestWith([['amount' => '12']])]
    #[TestWith([['amount' => 12.5]])]
    #[TestWith([['amount' => 2147483648]])]
    #[TestWith([[]])]
    public function testRejectsInvalidAmount(array $payload): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', $payload);

        self::assertResponseStatusCodeSame(422);
        $transport = self::getContainer()->get('messenger.transport.process_payment');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([], $transport->getSent());
        self::assertSame([], $this->searchIndex()->added);
    }

    #[TestWith(['not json', 400])]
    #[TestWith(['[5000]', 422])]
    #[TestWith(['5000', 422])]
    #[TestWith(['{"amount":null}', 422])]
    public function testMalformedBodiesAreRejectedWithoutAnOrder(string $body, int $status): void
    {
        $client = self::createClient();
        $client->request('POST', '/orders', server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        self::assertResponseStatusCodeSame($status);
        $transport = self::getContainer()->get('messenger.transport.process_payment');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([], $transport->getSent());
    }

    public function testAnotherContentTypeIsUnsupported(): void
    {
        $client = self::createClient();
        $client->request('POST', '/orders', ['amount' => 5000]);

        self::assertResponseStatusCodeSame(415);
    }

    public function testValidationErrorsAreJsonWhateverTheClientAccepts(): void
    {
        $client = self::createClient();
        $client->request('POST', '/orders', server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount":0}');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertJson((string) $client->getResponse()->getContent());
    }

    /**
     * @return array<string, array<array-key, mixed>> the violations by property path
     */
    private function violations(string|false $content): array
    {
        $body = json_decode((string) $content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['violations'] ?? null);
        $byPath = [];
        foreach ($body['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['propertyPath'] ?? null);
            $byPath[$violation['propertyPath']] = $violation;
        }

        return $byPath;
    }

    /**
     * @return list<object>
     */
    private function sentPayments(): array
    {
        $transport = self::getContainer()->get('messenger.transport.process_payment');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private function searchIndex(): RecordingOrderIndex
    {
        $index = self::getContainer()->get(RecordingOrderIndex::class);
        self::assertInstanceOf(RecordingOrderIndex::class, $index);

        return $index;
    }
}
