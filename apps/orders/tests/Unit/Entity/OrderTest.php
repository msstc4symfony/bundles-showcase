<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Buyer;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Entity\PaymentInstrument;
use App\Entity\UsdtNetwork;
use InvalidArgumentException;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Doctrine\Shared\Money\MoneyMappingException;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\ElectronicAddress;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\InvoiceTypeCode;
use MSSTC4PHP\ValueObject\Finance\Bic;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Card\PaymentCardNumber;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use MSSTC4PHP\ValueObject\Gs1\Key\Gtin;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use MSSTC4PHP\ValueObject\Identifiers\Publication\Isbn;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    #[TestWith([0])]
    #[TestWith([-1])]
    public function testRejectsANonPositiveAmount(int $amount): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Order($amount);
    }

    public function testAnOrderOfOnlyAnAmountIsInEuroWithoutBuyerItemsOrInstrument(): void
    {
        $order = new Order(5000);

        self::assertSame(CurrencyCode::EUR, $order->currency());
        self::assertTrue($order->total()->equals(new MoneyAmount(5000, CurrencyCode::EUR)));
        self::assertNull($order->buyer());
        self::assertNull($order->payment());
        self::assertSame([], $order->items());
    }

    public function testTheTotalIsTheAmountInMinorUnitsOfTheCurrency(): void
    {
        $order = new Order(1234, CurrencyCode::JPY);

        self::assertSame('1234', $order->total()->toDecimalString());
        self::assertSame('12.34', new Order(1234, CurrencyCode::EUR)->total()->toDecimalString());
    }

    public function testRefusesACurrencyWithoutIsoMinorUnits(): void
    {
        $this->expectException(MoneyMappingException::class);

        new Order(100, CurrencyCode::XEU);
    }

    public function testKeepsOnlyTheMaskedCardNumber(): void
    {
        $order = new Order(100, payment: PaymentInstrument::card(PaymentCardNumber::from('4111-1111-1111-1111')));

        $payment = $order->payment();
        self::assertInstanceOf(PaymentInstrument::class, $payment);
        self::assertSame('411111******1111', $payment->maskedCard);
        self::assertSame('card', $payment->method());
        self::assertNull($payment->iban);
        self::assertStringNotContainsString('4111111111111111', serialize($order));
    }

    public function testABankAccountHasNoCard(): void
    {
        $order = new Order(100, payment: PaymentInstrument::bankAccount(Iban::from('DE89 3704 0044 0532 0130 00'), Bic::from('COBADEFFXXX')));

        $payment = $order->payment();
        self::assertInstanceOf(PaymentInstrument::class, $payment);
        self::assertSame('bank_account', $payment->method());
        self::assertSame('DE89370400440532013000', $payment->iban?->value);
        self::assertNull($payment->maskedCard);
    }

    public function testRussianBankDetailsAreAnInstrumentWithAMaskedAccount(): void
    {
        $order = new Order(100, payment: PaymentInstrument::ruBankAccount(AccountNumber::from('40702810138250123017'), Bik::from('044525225')));

        $payment = $order->payment();
        self::assertInstanceOf(PaymentInstrument::class, $payment);
        self::assertSame('ru_bank_account', $payment->method());
        self::assertSame('40**************3017', $payment->maskedRuAccount());
        self::assertSame('044525225', $payment->bik?->value);
        self::assertNull($payment->iban);
        self::assertNull($payment->maskedCard);
    }

    public function testABuyerWithoutAnyPartIsNoBuyer(): void
    {
        self::assertNull(new Order(100, buyer: new Buyer())->buyer());
        self::assertSame(CountryCode::DE, new Order(100, buyer: new Buyer(country: CountryCode::DE))->buyer()?->country);
    }

    public function testItemsKeepTheirProductAndQuantityInOrder(): void
    {
        $order = new Order(100);
        $order->addItem(Gtin::from('4006381333931'), 3);
        $order->addItem(Isbn::from('0-306-40615-2'), 1);

        $items = $order->items();
        self::assertCount(2, $items);
        self::assertSame('4006381333931', $items[0]->gtin()?->value);
        self::assertNull($items[0]->isbn());
        self::assertSame(3, $items[0]->quantity());
        self::assertSame('0306406152', $items[1]->isbn()?->value);
        self::assertSame($order, $items[1]->order());
    }

    #[TestWith([0])]
    #[TestWith([10_001])]
    public function testRefusesAQuantityOutOfRange(int $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Order(100)->addItem(Gtin::from('4006381333931'), $quantity);
    }

    public function testRefusesMoreItemsThanTheLimit(): void
    {
        $order = new Order(100);
        for ($i = 0; $i < Order::MAX_ITEMS; $i++) {
            $order->addItem(Gtin::from('4006381333931'), 1);
        }

        $this->expectException(InvalidArgumentException::class);

        $order->addItem(Gtin::from('4006381333931'), 1);
    }

    public function testThePaymentResultSettlesOnceWithItsReference(): void
    {
        $order = new Order(100);
        $reference = CreditorReference::fromParts('539007547034');

        $order->applyPayment(true, $reference);
        $order->applyPayment(false);

        self::assertSame(OrderStatus::Paid, $order->status());
        self::assertSame('RF18539007547034', $order->paymentReference()?->value);
    }

    public function testAnOrderWithoutAnInvoiceTypeCodeIsACommercialInvoice(): void
    {
        self::assertSame(InvoiceTypeCode::COMMERCIAL_INVOICE, new Order(100)->invoiceTypeCode()->value);
        self::assertTrue(new Order(100, invoiceTypeCode: InvoiceTypeCode::from('381'))->invoiceTypeCode()->isCreditNote());
    }

    public function testAPostalAddressMustBeInTheBuyersCountry(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Buyer(country: CountryCode::FR, address: PostalAddress::of(CountryCode::DE, 'Musterstadt', ['Musterstraße 1'], '12345'));
    }

    public function testABuyerWithOnlyAnElectronicAddressIsNotEmpty(): void
    {
        self::assertFalse(new Buyer(electronicAddress: ElectronicAddress::from('0088:4000001000005'))->isEmpty());
    }

    #[TestWith(['0088:4000001000005', '0088:***'])]
    #[TestWith(['EM:buyer@example.com', 'EM:***'])]
    #[TestWith(['em:buyer@example.com', 'EM:***'])]
    #[TestWith(['0088:Jane Doe, Musterstraße 1', '0088:***'])]
    #[TestWith(['0060:jane＠example.com', '0060:***'])]
    #[TestWith(['9930:+49 170 0000000', '9930:***'])]
    #[TestWith(['0007:5560000000', '0007:***'])]
    #[TestWith(['9929:CZ0000000000', '9929:***'])]
    #[TestWith(['9999:4000001000005', '9999:***'])]
    public function testTheReadViewShowsOnlyTheScheme(string $address, string $masked): void
    {
        self::assertSame($masked, new Buyer(electronicAddress: ElectronicAddress::from($address))->maskedElectronicAddress());
        self::assertNull(new Buyer()->maskedElectronicAddress());
    }

    public function testAUsdtInstrumentKeepsTheAddressOfItsNetwork(): void
    {
        $tron = PaymentInstrument::usdt(TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe'));
        $evm = PaymentInstrument::usdt(EvmAddress::from('0x0123456789abcdef0123456789abcdef01234567'));

        self::assertSame('usdt', $tron->method());
        self::assertSame(UsdtNetwork::Tron, $tron->usdtNetwork());
        self::assertNull($tron->evmAddress);
        self::assertSame(UsdtNetwork::Ethereum, $evm->usdtNetwork());
        self::assertSame('0x0123456789abcDEF0123456789abCDef01234567', $evm->usdtAddress()?->value);
        self::assertNull($evm->tronAddress);
        self::assertFalse($evm->isNone());
        self::assertNull(PaymentInstrument::none()->usdtNetwork());
    }
}
