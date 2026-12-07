<?php

declare(strict_types=1);

namespace App\E2e\Tests;

use App\E2e\Client\DemoOrderDetails;
use PHPUnit\Framework\TestCase;

/**
 * make demo-traffic sends 60 orders; the rotation must keep covering every block, and no order may carry a value orders
 * refuses except the planned invalid VAT number.
 */
final class DemoOrderDetailsTest extends TestCase
{
    private const int ORDERS = 60;

    public function testTheRotationCoversEveryPaymentKindNetworkAndInvoiceType(): void
    {
        $payments = [];
        $networks = [];
        $invoiceTypes = [];
        for ($i = 1; $i <= self::ORDERS; $i++) {
            $details = DemoOrderDetails::of($i);
            if (isset($details['payment'])) {
                $payments[] = (string) array_key_first($details['payment']);
            }
            if (isset($details['payment']['usdt'])) {
                $networks[] = $details['payment']['usdt']['network'];
            }
            if (isset($details['invoiceTypeCode'])) {
                $invoiceTypes[] = $details['invoiceTypeCode'];
            }
        }

        self::assertEqualsCanonicalizing(['iban', 'cardNumber', 'ruAccount', 'usdt'], array_values(array_unique($payments)));
        self::assertEqualsCanonicalizing(['tron', 'ethereum'], array_values(array_unique($networks)));
        self::assertEqualsCanonicalizing(['380', '381'], array_values(array_unique($invoiceTypes)));
    }

    public function testTheGermanPostcodeKeepsFiveDigitsForAnyOrderNumber(): void
    {
        foreach ([3, 60, 89_997, 90_000, 179_997, 1_000_002] as $i) {
            $postalCode = DemoOrderDetails::of($i)['buyer']['address']['postalCode'] ?? null;
            self::assertIsString($postalCode);
            self::assertMatchesRegularExpression('/^\d{5}$/D', $postalCode, (string) $i);
        }
    }
}
