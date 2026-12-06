<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Payment;
use InvalidArgumentException;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\Finance\Iban;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentTest extends TestCase
{
    private const string ORDER_ID = '0190e0f6-0000-7000-8000-000000000001';

    public function testABankAccountPaymentGetsAnIso11649ReferenceFromTheOrderId(): void
    {
        $payment = new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, Iban::from('DE89370400440532013000'));

        // The last 21 hexadecimal digits of the order id, the longest body ISO 11649 allows.
        self::assertEquals(CreditorReference::fromParts('070008000000000000001'), $payment->reference());
    }

    public function testADeclinedBankAccountPaymentHasNoReference(): void
    {
        self::assertNull(new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), false, Iban::from('DE89370400440532013000'))->reference());
    }

    public function testACardPaymentHasNoReference(): void
    {
        self::assertNull(new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, maskedCard: '411111******1111')->reference());
    }

    #[TestWith(['4111111111111111'])]
    #[TestWith(['4111 1111 1111 1111'])]
    #[TestWith(['****'])]
    public function testRefusesACardNumberThatIsNotMasked(string $card): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, maskedCard: $card);
    }

    public function testRefusesABankAccountAndACardTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, Iban::from('DE89370400440532013000'), maskedCard: '411111******1111');
    }

    public function testRefusesAnOrderIdThatIsNotAUuid(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment('order-1', new MoneyAmount(100, CurrencyCode::EUR), true);
    }

    public function testARussianBankPaymentKeepsBothPartsAndHasNoReference(): void
    {
        $payment = new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::RUB), true, ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225'));

        self::assertSame('40702810138250123017', $payment->ruAccount()?->value);
        self::assertSame('044525225', $payment->bik()?->value);
        self::assertNull($payment->reference());
    }

    public function testRefusesARussianAccountWithoutItsBik(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::RUB), true, ruAccount: AccountNumber::from('40702810138250123017'));
    }

    public function testRefusesARussianAccountAndACardTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::RUB), true, maskedCard: '411111******1111', ruAccount: AccountNumber::from('40702810138250123017'), bik: Bik::from('044525225'));
    }

    public function testRefusesAnIbanWithABik(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, Iban::from('DE89370400440532013000'), bik: Bik::from('044525225'));
    }

    public function testAUsdtPaymentHasNoReference(): void
    {
        $payment = new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::USD), true, tronAddress: TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe'));

        self::assertSame('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe', $payment->tronAddress()?->value);
        self::assertNull($payment->reference());
    }

    public function testRefusesATronAndAnEvmAddressTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::USD), true, tronAddress: TronAddress::from('TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe'), evmAddress: EvmAddress::from('0x0123456789abcDEF0123456789abCDef01234567'));
    }

    public function testRefusesABankAccountAndAUsdtAddressTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Payment(self::ORDER_ID, new MoneyAmount(100, CurrencyCode::EUR), true, Iban::from('DE89370400440532013000'), evmAddress: EvmAddress::from('0x0123456789abcDEF0123456789abCDef01234567'));
    }
}
