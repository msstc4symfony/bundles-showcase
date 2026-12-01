<?php

declare(strict_types=1);

namespace App\E2e\Client;

/**
 * The value-object blocks of make demo-traffic: every third order carries them, a bank account, a card and Russian bank details in turn (every other
 * Russian account has a wrong control key, which billing declines);
 * every eleventh has a VAT number orders refuses (422).
 *
 * @phpstan-import-type OrderDetails from GatewayClient
 */
final class DemoOrderDetails
{
    private const string RU_ACCOUNT = '40702810138250123017';

    private const string RU_ACCOUNT_WRONG_KEY = '40702810238250123017';

    private const string BIK = '044525225';

    private const array CURRENCIES = ['EUR', 'PLN', 'JPY'];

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

        $kind = intdiv($i, 3) % 3;

        return [
            'currency' => $kind === 2 ? 'RUB' : self::CURRENCIES[$kind],
            'buyer' => [
                'email' => sprintf('buyer%d@example.com', $i),
                'country' => 'DE',
                'vatNumber' => sprintf('DE%09d', 100_000_000 + $i),
                'contactName' => ['family' => 'Smith', 'given' => 'John'],
            ],
            'items' => [['gtin' => '4006381333931', 'quantity' => random_int(1, 5)], ['isbn' => '978-0-306-40615-7', 'quantity' => 1]],
            'payment' => match ($kind) {
                0 => ['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX'],
                1 => ['cardNumber' => '4111 1111 1111 1111'],
                default => ['ruAccount' => intdiv($i, 9) % 2 === 0 ? self::RU_ACCOUNT : self::RU_ACCOUNT_WRONG_KEY, 'bik' => self::BIK],
            },
        ];
    }
}
