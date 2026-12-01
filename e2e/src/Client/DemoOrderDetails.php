<?php

declare(strict_types=1);

namespace App\E2e\Client;

/**
 * The value-object blocks of make demo-traffic: every third order carries them, a bank account and a card in turn;
 * every eleventh has a VAT number orders refuses (422).
 *
 * @phpstan-import-type OrderDetails from GatewayClient
 */
final class DemoOrderDetails
{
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

        return [
            'currency' => self::CURRENCIES[intdiv($i, 3) % \count(self::CURRENCIES)],
            'buyer' => [
                'email' => sprintf('buyer%d@example.com', $i),
                'country' => 'DE',
                'vatNumber' => sprintf('DE%09d', 100_000_000 + $i),
                'contactName' => ['family' => 'Smith', 'given' => 'John'],
            ],
            'items' => [['gtin' => '4006381333931', 'quantity' => random_int(1, 5)], ['isbn' => '978-0-306-40615-7', 'quantity' => 1]],
            'payment' => $i % 2 === 0 ? ['cardNumber' => '4111 1111 1111 1111'] : ['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX'],
        ];
    }
}
