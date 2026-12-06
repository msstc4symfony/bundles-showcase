<?php

declare(strict_types=1);

namespace App\Tests\Unit\Search;

use App\Entity\Buyer;
use App\Entity\Order;
use App\Entity\PaymentInstrument;
use App\Search\ElasticaOrderIndex;
use App\Tests\Support\RecordingOperationMonitor;
use App\Tests\Support\ThrowingOperationMonitor;
use DateTimeInterface;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Elastica\Document;
use Elastica\Index;
use Elastica\Response;
use LogicException;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Documents\Name\GB\FamilyName;
use MSSTC4PHP\ValueObject\Documents\Name\GB\GivenName;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\ElectronicAddress;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\InvoiceTypeCode;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use MSSTC4PHP\ValueObject\Gs1\Key\Gtin;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use MSSTC4PHP\ValueObject\Identifiers\Publication\Isbn;
use MSSTC4PHP\ValueObject\Identity\EmailAddress;
use MSSTC4PHP\ValueObject\Organisations\EU\VatNumber;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Throwable;

final class ElasticaOrderIndexTest extends TestCase
{
    public function testAddsTheOrderUnderItsId(): void
    {
        $order = new Order(5000);
        $index = $this->createMock(Index::class);
        $index->expects(self::once())
            ->method('addDocument')
            ->with(self::callback(static function (Document $document) use ($order): bool {
                self::assertSame($order->id(), $document->getId());
                self::assertSame([
                    'id' => $order->id(),
                    'status' => 'pending',
                    'amount' => 5000,
                    'currency' => 'EUR',
                    'invoiceTypeCode' => '380',
                    'createdAt' => $order->createdAt()->format(DateTimeInterface::ATOM),
                    'buyerCountry' => null,
                    'buyerVatNumber' => null,
                    'buyerAddress' => null,
                    'items' => [],
                    'paymentMethod' => null,
                    'maskedCard' => null,
                ], $document->getData());

                return true;
            }))
            ->willReturn(new Response('{"result":"created"}', 201))
        ;

        new ElasticaOrderIndex($index, new RecordingOperationMonitor(), new NullLogger())->add($order);
    }

    public function testIndexesValueObjectsInTheirCanonicalFormWithoutPersonalData(): void
    {
        $order = new Order(
            1999,
            CurrencyCode::PLN,
            new Buyer(EmailAddress::from('buyer@example.com'), CountryCode::PL, VatNumber::from('pl 123-456-78-90'), new PersonName(FamilyName::from('Smith'), GivenName::from('John'))),
            PaymentInstrument::card(PaymentCardNumber::from('4111 1111 1111 1111')),
        );
        $order->addItem(Gtin::from('4006381333931'), 2);
        $order->addItem(Isbn::from('978-0-306-40615-7'), 1);

        $document = ElasticaOrderIndex::document($order);

        self::assertSame('PLN', $document['currency']);
        self::assertSame('PL', $document['buyerCountry']);
        self::assertSame('PL1234567890', $document['buyerVatNumber']);
        self::assertSame([
            ['gtin' => '4006381333931', 'isbn' => null, 'quantity' => 2],
            ['gtin' => null, 'isbn' => '9780306406157', 'quantity' => 1],
        ], $document['items']);
        self::assertSame('card', $document['paymentMethod']);
        self::assertSame('411111******1111', $document['maskedCard']);
        $encoded = json_encode($document, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('4111111111111111', $encoded);
        self::assertStringNotContainsString('buyer@example.com', $encoded);
        self::assertStringNotContainsString('Smith', $encoded);
    }

    public function testTheRussianAccountNeverReachesTheIndex(): void
    {
        $order = new Order(5000, CurrencyCode::RUB, payment: PaymentInstrument::ruBankAccount(AccountNumber::from('40702810138250123017'), Bik::from('044525225')));

        $document = ElasticaOrderIndex::document($order);

        self::assertSame('ru_bank_account', $document['paymentMethod']);
        self::assertStringNotContainsString('40702810138250123017', json_encode($document, JSON_THROW_ON_ERROR));
    }

    public function testThePostalAddressIsIndexedMaskedAndTheElectronicAddressNotAtAll(): void
    {
        $order = new Order(
            5000,
            buyer: new Buyer(
                country: CountryCode::DE,
                address: PostalAddress::of(CountryCode::DE, 'Musterstadt', ['Musterstraße 1'], '12345'),
                electronicAddress: ElectronicAddress::from('EM:buyer@example.com'),
            ),
            payment: PaymentInstrument::usdt(TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe')),
            invoiceTypeCode: InvoiceTypeCode::from('381'),
        );

        $document = ElasticaOrderIndex::document($order);

        self::assertSame('***, Musterstadt, 12***, DE', $document['buyerAddress']);
        self::assertSame('381', $document['invoiceTypeCode']);
        self::assertSame('usdt', $document['paymentMethod']);
        $encoded = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Musterstraße', $encoded);
        self::assertStringNotContainsString('12345', $encoded);
        self::assertStringNotContainsString('buyer@example.com', $encoded);
    }

    public function testASuccessfulIndexingSucceedsTheOperation(): void
    {
        $index = self::createStub(Index::class);
        $index->method('addDocument')->willReturn(new Response('{"result":"created"}', 201));
        $operations = new RecordingOperationMonitor();

        new ElasticaOrderIndex($index, $operations, new NullLogger())->add(new Order(5000));

        self::assertSame(['start orders.search_index', 'succeed', 'end'], $operations->calls());
        self::assertNull($operations->failure());
    }

    public function testAFailedIndexingFailsTheOperationLogsAndDoesNotThrow(): void
    {
        $failure = new NoNodeAvailableException('No alive nodes');
        $index = self::createStub(Index::class);
        $index->method('addDocument')->willThrowException($failure);
        $operations = new RecordingOperationMonitor();
        $logger = new BufferingLogger();

        new ElasticaOrderIndex($index, $operations, $logger)->add(new Order(5000));

        self::assertSame(['start orders.search_index', 'fail', 'end'], $operations->calls());
        self::assertSame($failure, $operations->failure());
        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('error', $logs[0][0]);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failures(): iterable
    {
        yield 'unreachable cluster' => [new NoNodeAvailableException('No alive nodes')];
        yield 'PSR-18 client error' => [new class('Invalid request') extends RuntimeException implements ClientExceptionInterface {}];
        yield 'anything else' => [new LogicException('Unexpected')];
    }

    #[DataProvider('failures')]
    public function testAFailureIsLoggedInsteadOfThrown(Throwable $failure): void
    {
        $order = new Order(5000);
        $index = self::createStub(Index::class);
        $index->method('addDocument')->willThrowException($failure);
        $logger = new BufferingLogger();

        new ElasticaOrderIndex($index, new RecordingOperationMonitor(), $logger)->add($order);

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame($order->id(), $logs[0][2]['orderId'] ?? null);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function brokenMonitors(): iterable
    {
        yield 'start throws, indexing works' => [true, false];
        yield 'start throws, indexing fails' => [true, true];
        yield 'handle throws, indexing works' => [false, false];
        yield 'handle throws, indexing fails' => [false, true];
    }

    #[DataProvider('brokenMonitors')]
    public function testABrokenMonitorNeverMakesAddThrow(bool $startThrows, bool $indexingFails): void
    {
        $index = self::createStub(Index::class);
        if ($indexingFails) {
            $index->method('addDocument')->willThrowException(new NoNodeAvailableException('No alive nodes'));
        } else {
            $index->method('addDocument')->willReturn(new Response('{"result":"created"}', 201));
        }

        $logger = new BufferingLogger();

        new ElasticaOrderIndex($index, new ThrowingOperationMonitor($startThrows), $logger)->add(new Order(5000));

        $levels = array_column($logger->cleanLogs(), 0);
        self::assertContains('warning', $levels);
        self::assertSame($indexingFails, \in_array('error', $levels, true));
    }
}
