<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OrdersByVatNumberControllerTest extends WebTestCase
{
    public function testFindsTheOrdersOfTheBuyerWithoutPersonalOrBankData(): void
    {
        $vatNumber = 'DE' . random_int(100_000_000, 999_999_999);
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 700,
            'currency' => 'PLN',
            'buyer' => ['vatNumber' => $vatNumber, 'email' => 'buyer@example.com', 'contactName' => ['family' => 'Smith']],
            'payment' => ['iban' => 'DE89370400440532013000'],
        ]);

        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);
        $client->jsonRequest('POST', '/orders', ['amount' => 800]);

        $client->request('GET', '/orders/by-vat/' . rawurlencode(strtolower(chunk_split($vatNumber, 4, ' '))));

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        foreach (['buyer@example.com', 'Smith', 'DE89370400440532013000', '*', 'payment', 'buyer'] as $hidden) {
            self::assertStringNotContainsString($hidden, $content);
        }

        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame($vatNumber, $body['vatNumber'] ?? null);
        self::assertIsList($body['orders'] ?? null);
        self::assertCount(1, $body['orders']);
        self::assertIsArray($body['orders'][0]);
        self::assertIsString($body['orders'][0]['createdAt'] ?? null);
        self::assertSame(
            ['id' => $created['id'], 'status' => 'pending', 'amount' => 700, 'currency' => 'PLN', 'createdAt' => $body['orders'][0]['createdAt']],
            $body['orders'][0],
        );
    }

    /**
     * The argument resolver refuses the value before the controller: no order lookup, and the value is not echoed.
     */
    #[TestWith(['DE12345'])]
    #[TestWith(['GB123456789'])]
    #[TestWith(['XX999999999'])]
    public function testAnInvalidVatNumberIsNotFoundWithoutEchoingIt(string $vatNumber): void
    {
        $client = self::createClient();
        $client->request('GET', '/orders/by-vat/' . $vatNumber);

        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($vatNumber, (string) $client->getResponse()->getContent());
    }
}
