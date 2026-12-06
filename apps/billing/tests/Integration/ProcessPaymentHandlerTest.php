<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Payment;
use App\Message\PaymentProcessed;
use App\Message\ProcessPayment;
use App\MessageHandler\ProcessPaymentHandler;
use App\Repository\PaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

final class ProcessPaymentHandlerTest extends KernelTestCase
{
    public function testApprovesAndReplies(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 5000));

        self::assertEquals([new PaymentProcessed($orderId, true)], $this->replies());
    }

    public function testDeclinesAboveTheLimit(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 150000));

        self::assertEquals([new PaymentProcessed($orderId, false)], $this->replies());
    }

    public function testRedeliveryDoesNotPayTwice(): void
    {
        $orderId = Uuid::v7()->toRfc4122();
        $message = new ProcessPayment($orderId, 5000);

        $this->handler()($message);
        $this->handler()($message);

        $payments = self::getContainer()->get(PaymentRepository::class);
        self::assertInstanceOf(PaymentRepository::class, $payments);
        self::assertSame(1, $payments->count(['orderId' => $orderId]));
        // A redelivery still answers, so orders is not left pending.
        self::assertEquals([new PaymentProcessed($orderId, true), new PaymentProcessed($orderId, true)], $this->replies());
    }

    public function testStoresTheMoneyAndTheBankAccountAndAnswersWithACreditorReference(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 1999, CurrencyCode::PLN, Iban::from('DE89370400440532013000'), Bic::from('COBADEFFXXX')));

        $payment = $this->payments()->findOneByOrderId($orderId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertTrue($payment->amount()->equals(new MoneyAmount(1999, CurrencyCode::PLN)));
        self::assertSame('DE89370400440532013000', $payment->iban()?->value);
        self::assertSame('COBADEFFXXX', $payment->bic()?->value);
        self::assertNull($payment->maskedCard());
        $reference = $payment->reference();
        self::assertInstanceOf(CreditorReference::class, $reference);
        self::assertSame(strtoupper(substr(str_replace('-', '', $orderId), -21)), $reference->body());
        self::assertEquals([new PaymentProcessed($orderId, true, $reference)], $this->replies());
    }

    public function testStoresAMaskedCardWithoutAReference(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 5000, maskedCard: '411111******1111'));

        $payment = $this->payments()->findOneByOrderId($orderId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame('411111******1111', $payment->maskedCard());
        self::assertNull($payment->iban());
        self::assertEquals([new PaymentProcessed($orderId, true)], $this->replies());
    }

    public function testApprovesAndStoresRussianBankDetailsWithAValidKey(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 5000, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225')));

        $payment = $this->payments()->findOneByOrderId($orderId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame('40702810138250123017', $payment->ruAccount()?->value);
        self::assertSame('044525225', $payment->bik()?->value);
        self::assertNull($payment->reference());
        self::assertEquals([new PaymentProcessed($orderId, true)], $this->replies());
    }

    public function testDeclinesRussianBankDetailsWithAWrongKey(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 5000, ruAccount: AccountNumber::from('40702810238250123017'), bik: Bik::from('044525225')));

        $payment = $this->payments()->findOneByOrderId($orderId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertFalse($payment->isApproved());
        self::assertEquals([new PaymentProcessed($orderId, false)], $this->replies());
    }

    /**
     * No key or ownership check exists for a wallet address: the amount limit alone decides. Derived addresses, not
     * wallets.
     */
    public function testStoresAUsdtAddressAndDecidesByTheAmountAlone(): void
    {
        $tronOrder = Uuid::v7()->toRfc4122();
        $evmOrder = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($tronOrder, 5000, CurrencyCode::USD, tronAddress: TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe')));
        $this->handler()(new ProcessPayment($evmOrder, 150000, CurrencyCode::USD, evmAddress: EvmAddress::from('0x0123456789abcDEF0123456789abCDef01234567')));

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $tron = $this->payments()->findOneByOrderId($tronOrder);
        $evm = $this->payments()->findOneByOrderId($evmOrder);
        self::assertInstanceOf(Payment::class, $tron);
        self::assertInstanceOf(Payment::class, $evm);
        self::assertSame('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe', $tron->tronAddress()?->value);
        self::assertNull($tron->evmAddress());
        self::assertSame('0x0123456789abcDEF0123456789abCDef01234567', $evm->evmAddress()?->value);
        self::assertNull($tron->reference());
        self::assertEquals([new PaymentProcessed($tronOrder, true), new PaymentProcessed($evmOrder, false)], $this->replies());
    }

    public function testApprovesATreasuryAccountWhoseKeyIsOutsideTheScheme(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        $this->handler()(new ProcessPayment($orderId, 5000, ruAccount: AccountNumber::from('03100643000000017300'), bik: Bik::from('044525225')));

        self::assertEquals([new PaymentProcessed($orderId, true)], $this->replies());
    }

    public function testAnAccountWithoutItsBikIsUnrecoverableAndNotStored(): void
    {
        $orderId = Uuid::v7()->toRfc4122();

        try {
            $this->handler()(new ProcessPayment($orderId, 5000, ruAccount: AccountNumber::from('40702810138250123017')));
            self::fail('The message must be refused.');
        } catch (UnrecoverableMessageHandlingException) {
            self::assertNotInstanceOf(Payment::class, $this->payments()->findOneByOrderId($orderId));
            self::assertSame([], $this->replies());
        }
    }

    private function payments(): PaymentRepository
    {
        $payments = self::getContainer()->get(PaymentRepository::class);
        self::assertInstanceOf(PaymentRepository::class, $payments);

        return $payments;
    }

    private function handler(): ProcessPaymentHandler
    {
        $handler = self::getContainer()->get(ProcessPaymentHandler::class);
        self::assertInstanceOf(ProcessPaymentHandler::class, $handler);

        return $handler;
    }

    /**
     * @return list<object>
     */
    private function replies(): array
    {
        $transport = self::getContainer()->get('messenger.transport.payment_processed');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
    }
}
