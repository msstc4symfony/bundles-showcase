<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\PaymentProcessed;
use App\Message\ProcessPayment;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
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
 * The wire form of the AMQP messages, through the serializer of the symfony_serializer transport. orders'
 * PaymentMessagesSerializationTest holds the same bodies: change both together.
 */
final class PaymentMessagesSerializationTest extends KernelTestCase
{
    private const string PROCESS_PAYMENT = '{"orderId":"0190e0f6-0000-7000-8000-000000000001","amount":1999,"currency":"PLN","iban":"DE89370400440532013000","bic":"COBADEFFXXX","maskedCard":null,"ruAccount":null,"bik":null,"tronAddress":null,"evmAddress":null}';

    private const string PROCESS_PAYMENT_BY_CARD = '{"orderId":"0190e0f6-0000-7000-8000-000000000002","amount":5000,"currency":"EUR","iban":null,"bic":null,"maskedCard":"411111******1111","ruAccount":null,"bik":null,"tronAddress":null,"evmAddress":null}';

    private const string PROCESS_PAYMENT_BY_RU_ACCOUNT = '{"orderId":"0190e0f6-0000-7000-8000-000000000003","amount":5000,"currency":"RUB","iban":null,"bic":null,"maskedCard":null,"ruAccount":"40702810138250123017","bik":"044525225","tronAddress":null,"evmAddress":null}';

    private const string PROCESS_PAYMENT_TO_TRON = '{"orderId":"0190e0f6-0000-7000-8000-000000000004","amount":5000,"currency":"USD","iban":null,"bic":null,"maskedCard":null,"ruAccount":null,"bik":null,"tronAddress":"TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe","evmAddress":null}';

    private const string PROCESS_PAYMENT_TO_EVM = '{"orderId":"0190e0f6-0000-7000-8000-000000000005","amount":5000,"currency":"USD","iban":null,"bic":null,"maskedCard":null,"ruAccount":null,"bik":null,"tronAddress":null,"evmAddress":"0x0123456789abcDEF0123456789abCDef01234567"}';

    /** A body of the orders before the USDT payout: no tronAddress or evmAddress key. */
    private const string PROCESS_PAYMENT_BEFORE_USDT = '{"orderId":"0190e0f6-0000-7000-8000-000000000003","amount":5000,"currency":"RUB","iban":null,"bic":null,"maskedCard":null,"ruAccount":"40702810138250123017","bik":"044525225"}';

    private const string PAYMENT_PROCESSED = '{"orderId":"0190e0f6-0000-7000-8000-000000000001","approved":true,"reference":"RF18539007547034"}';

    public function testProcessPaymentFromOrdersRebuildsTheMoneyAndTheBankAccount(): void
    {
        $message = $this->transportSerializer()->decode(['body' => self::PROCESS_PAYMENT, 'headers' => ['type' => ProcessPayment::class]])->getMessage();

        self::assertEquals(
            new ProcessPayment('0190e0f6-0000-7000-8000-000000000001', 1999, CurrencyCode::PLN, Iban::from('DE89370400440532013000'), Bic::from('COBADEFFXXX')),
            $message,
        );
        self::assertInstanceOf(ProcessPayment::class, $message);
        self::assertSame('19.99', $message->money()->toDecimalString());
    }

    public function testProcessPaymentByCardArrivesWithTheMaskedCardOnly(): void
    {
        $message = $this->transportSerializer()->decode(['body' => self::PROCESS_PAYMENT_BY_CARD, 'headers' => ['type' => ProcessPayment::class]])->getMessage();

        self::assertEquals(new ProcessPayment('0190e0f6-0000-7000-8000-000000000002', 5000, maskedCard: '411111******1111'), $message);
    }

    public function testProcessPaymentByRussianBankDetailsRebuildsTheAccountAndTheBik(): void
    {
        $message = $this->transportSerializer()->decode(['body' => self::PROCESS_PAYMENT_BY_RU_ACCOUNT, 'headers' => ['type' => ProcessPayment::class]])->getMessage();

        self::assertEquals(
            new ProcessPayment('0190e0f6-0000-7000-8000-000000000003', 5000, CurrencyCode::RUB, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225')),
            $message,
        );
    }

    /**
     * Derived addresses, not wallets; the EVM address travels in its EIP-55 form.
     */
    public function testAUsdtPayoutTravelsAsTheCanonicalAddressOfItsNetwork(): void
    {
        $tron = new ProcessPayment('0190e0f6-0000-7000-8000-000000000004', 5000, CurrencyCode::USD, tronAddress: TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe'));
        $evm = new ProcessPayment('0190e0f6-0000-7000-8000-000000000005', 5000, CurrencyCode::USD, evmAddress: EvmAddress::from('0x0123456789abcdef0123456789abcdef01234567'));

        $encodedTron = $this->transportSerializer()->encode(new Envelope($tron));
        $encodedEvm = $this->transportSerializer()->encode(new Envelope($evm));

        self::assertSame(self::PROCESS_PAYMENT_TO_TRON, $encodedTron['body']);
        self::assertSame(self::PROCESS_PAYMENT_TO_EVM, $encodedEvm['body']);
        self::assertEquals($tron, $this->transportSerializer()->decode($encodedTron)->getMessage());
        self::assertEquals($evm, $this->transportSerializer()->decode($encodedEvm)->getMessage());
    }

    public function testAMessageOfTheOrdersBeforeUsdtStillDecodes(): void
    {
        $decoded = $this->transportSerializer()->decode(['body' => self::PROCESS_PAYMENT_BEFORE_USDT, 'headers' => ['type' => ProcessPayment::class]]);

        self::assertEquals(
            new ProcessPayment('0190e0f6-0000-7000-8000-000000000003', 5000, CurrencyCode::RUB, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225')),
            $decoded->getMessage(),
        );
    }

    public function testAMessageOfAnOlderOrdersDecodesAsEuroWithoutAnInstrument(): void
    {
        $message = $this->transportSerializer()->decode([
            'body' => '{"orderId":"0190e0f6-0000-7000-8000-000000000001","amount":5000}',
            'headers' => ['type' => ProcessPayment::class],
        ])->getMessage();

        self::assertEquals(new ProcessPayment('0190e0f6-0000-7000-8000-000000000001', 5000), $message);
    }

    public function testPaymentProcessedCarriesTheCreditorReferenceInItsCanonicalForm(): void
    {
        $message = new PaymentProcessed('0190e0f6-0000-7000-8000-000000000001', true, CreditorReference::fromParts('5390 0754 7034'));

        $encoded = $this->transportSerializer()->encode(new Envelope($message));

        self::assertSame(self::PAYMENT_PROCESSED, $encoded['body']);
        self::assertEquals($message, $this->transportSerializer()->decode($encoded)->getMessage());
    }

    private function transportSerializer(): SerializerInterface
    {
        // The transports' default_serializer; the in-memory test transports do not serialize.
        $serializer = self::getContainer()->get('messenger.default_serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        return $serializer;
    }
}
