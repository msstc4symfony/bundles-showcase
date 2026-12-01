<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\PaymentProcessed;
use App\Message\ProcessPayment;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * The wire form of the AMQP messages, through the serializer of the symfony_serializer transport. billing's
 * PaymentMessagesSerializationTest holds the same bodies: change both together.
 */
final class PaymentMessagesSerializationTest extends KernelTestCase
{
    private const string PROCESS_PAYMENT = '{"orderId":"0190e0f6-0000-7000-8000-000000000001","amount":1999,"currency":"PLN","iban":"DE89370400440532013000","bic":"COBADEFFXXX","maskedCard":null,"ruAccount":null,"bik":null}';

    private const string PROCESS_PAYMENT_BY_CARD = '{"orderId":"0190e0f6-0000-7000-8000-000000000002","amount":5000,"currency":"EUR","iban":null,"bic":null,"maskedCard":"411111******1111","ruAccount":null,"bik":null}';

    private const string PROCESS_PAYMENT_BY_RU_ACCOUNT = '{"orderId":"0190e0f6-0000-7000-8000-000000000003","amount":5000,"currency":"RUB","iban":null,"bic":null,"maskedCard":null,"ruAccount":"40702810138250123017","bik":"044525225"}';

    private const string PAYMENT_PROCESSED = '{"orderId":"0190e0f6-0000-7000-8000-000000000001","approved":true,"reference":"RF18539007547034"}';

    public function testProcessPaymentCarriesTheValueObjectsInTheirCanonicalForm(): void
    {
        $message = new ProcessPayment('0190e0f6-0000-7000-8000-000000000001', 1999, CurrencyCode::PLN, Iban::from('DE89 3704 0044 0532 0130 00'), Bic::from('COBADEFFXXX'));

        $encoded = $this->transportSerializer()->encode(new Envelope($message));

        self::assertSame(self::PROCESS_PAYMENT, $encoded['body']);
        self::assertSame(ProcessPayment::class, $encoded['headers']['type'] ?? null);
        self::assertEquals($message, $this->transportSerializer()->decode($encoded)->getMessage());
    }

    public function testACardTravelsMaskedOnly(): void
    {
        $message = new ProcessPayment('0190e0f6-0000-7000-8000-000000000002', 5000, maskedCard: '411111******1111');

        $encoded = $this->transportSerializer()->encode(new Envelope($message));

        self::assertSame(self::PROCESS_PAYMENT_BY_CARD, $encoded['body']);
        self::assertEquals($message, $this->transportSerializer()->decode($encoded)->getMessage());
    }

    public function testRussianBankDetailsTravelAsAccountAndBik(): void
    {
        $message = new ProcessPayment('0190e0f6-0000-7000-8000-000000000003', 5000, CurrencyCode::RUB, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225'));

        $encoded = $this->transportSerializer()->encode(new Envelope($message));

        self::assertSame(self::PROCESS_PAYMENT_BY_RU_ACCOUNT, $encoded['body']);
        self::assertEquals($message, $this->transportSerializer()->decode($encoded)->getMessage());
    }

    public function testAMessageOfAnOlderOrdersDecodesAsEuroWithoutAnInstrument(): void
    {
        $decoded = $this->transportSerializer()->decode([
            'body' => '{"orderId":"0190e0f6-0000-7000-8000-000000000001","amount":5000}',
            'headers' => ['type' => ProcessPayment::class],
        ]);

        self::assertEquals(new ProcessPayment('0190e0f6-0000-7000-8000-000000000001', 5000), $decoded->getMessage());
    }

    public function testPaymentProcessedFromBillingRebuildsTheCreditorReference(): void
    {
        $decoded = $this->transportSerializer()->decode(['body' => self::PAYMENT_PROCESSED, 'headers' => ['type' => PaymentProcessed::class]]);

        $message = $decoded->getMessage();
        self::assertInstanceOf(PaymentProcessed::class, $message);
        self::assertInstanceOf(CreditorReference::class, $message->reference);
        self::assertTrue($message->reference->equals(CreditorReference::fromParts('539007547034')));
    }

    private function transportSerializer(): SerializerInterface
    {
        // The transports' default_serializer; the in-memory test transports do not serialize.
        $serializer = self::getContainer()->get('messenger.default_serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        return $serializer;
    }
}
