<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payment;

use App\Payment\DeclinePolicy;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DeclinePolicyTest extends TestCase
{
    #[TestWith([100000, true])]
    #[TestWith([100001, false])]
    #[TestWith([1, true])]
    public function testApprovesUpToTheLimit(int $amount, bool $approved): void
    {
        self::assertSame($approved, new DeclinePolicy(100000)->approves($amount));
    }

    public function testDeclinesARussianAccountWithAWrongKey(): void
    {
        self::assertFalse(new DeclinePolicy(100000)->approves(5000, AccountNumber::from('40702810238250123017'), Bik::from('044525225')));
    }

    public function testApprovesARussianAccountWithAValidKey(): void
    {
        self::assertTrue(new DeclinePolicy(100000)->approves(5000, AccountNumber::from('40702810138250123017'), Bik::from('044525225')));
    }

    public function testDoesNotDeclineATreasuryAccountForItsKey(): void
    {
        self::assertTrue(new DeclinePolicy(100000)->approves(5000, AccountNumber::from('03100643000000017300'), Bik::from('044525225')));
    }

    public function testDeclinesATreasuryAccountAboveTheLimit(): void
    {
        self::assertFalse(new DeclinePolicy(100000)->approves(100001, AccountNumber::from('03100643000000017300'), Bik::from('044525225')));
    }

    public function testStillDeclinesAValidRussianAccountAboveTheLimit(): void
    {
        self::assertFalse(new DeclinePolicy(100000)->approves(100001, AccountNumber::from('40702810138250123017'), Bik::from('044525225')));
    }
}
