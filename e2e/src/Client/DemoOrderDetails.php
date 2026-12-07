<?php

declare(strict_types=1);

namespace App\E2e\Client;

/**
 * The value-object blocks of make demo-traffic: every third order carries them, with a postal and an electronic address
 * and a bank account, a card, Russian bank details and a USDT payout in turn (every other Russian account has a wrong
 * control key, which billing declines; the USDT payouts alternate between Tron and Ethereum);
 * every eleventh has a VAT number orders refuses (422). Every other one of them is a credit note (381). The addresses
 * are derived placeholders, not real ones; the German postcode stays five digits for any order number.
 *
 * @phpstan-import-type OrderDetails from GatewayClient
 */
final class DemoOrderDetails
{
    private const string RU_ACCOUNT = '40702810138250123017';

    private const string RU_ACCOUNT_WRONG_KEY = '40702810238250123017';

    private const string BIK = '044525225';

    /** The 20 bytes 0123456789abcdef0123456789abcdef01234567 as a Tron address (0x41 prefix, base58check). */
    private const string TRON_ADDRESS = 'TA5DvvvmYbS75o3DKtgy2ATAGVHhpFkRLe';

    /** The same 20 bytes as an EVM address, sent lower case; orders answers in EIP-55 case. */
    private const string EVM_ADDRESS = '0x0123456789abcdef0123456789abcdef01234567';

    private const array CURRENCIES = ['EUR', 'JPY', 'RUB', 'USD'];

    /**
     * @return OrderDetails
     */
    public static function of(int $i): array
    {
        if ($i % 11 === 0) {
            return ['buyer' => ['vatNumber' => 'DE12345']];
        }

        if ($i % 3 !== 0) {
            return [];
        }

        $kind = intdiv($i, 3) % 4;

        return [
            'currency' => self::CURRENCIES[$kind],
            'invoiceTypeCode' => intdiv($i, 3) % 2 === 0 ? '380' : '381',
            'buyer' => [
                'email' => sprintf('buyer%d@example.com', $i),
                'country' => 'DE',
                'vatNumber' => sprintf('DE%09d', 100_000_000 + $i),
                'contactName' => ['family' => 'Smith', 'given' => 'John'],
                'address' => ['lines' => [sprintf('Musterstraße %d', $i)], 'locality' => 'Musterstadt', 'postalCode' => (string) (10_000 + $i % 90_000)],
                'electronicAddress' => $kind === 0 ? '0088:4000001000005' : sprintf('EM:buyer%d@example.com', $i),
            ],
            'items' => [['gtin' => '4006381333931', 'quantity' => random_int(1, 5)], ['isbn' => '978-0-306-40615-7', 'quantity' => 1]],
            'payment' => match ($kind) {
                0 => ['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX'],
                1 => ['cardNumber' => '4111 1111 1111 1111'],
                2 => ['ruAccount' => intdiv($i, 12) % 2 === 0 ? self::RU_ACCOUNT : self::RU_ACCOUNT_WRONG_KEY, 'bik' => self::BIK],
                default => ['usdt' => intdiv($i, 12) % 2 === 0
                    ? ['network' => 'tron', 'address' => self::TRON_ADDRESS]
                    : ['network' => 'ethereum', 'address' => self::EVM_ADDRESS]],
            },
        ];
    }
}
