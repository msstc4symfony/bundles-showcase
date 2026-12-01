<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OrdersByVatNumberControllerTest extends WebTestCase
{
    public function testFindsTheOrdersOfTheBuyerWhateverTheSpellingOfTheNumber(): void
    {
        $vatNumber = 'DE' . random_int(100_000_000, 999_999_999);
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 700, 'buyer' => ['vatNumber' => $vatNumber]]);

        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        $client->jsonRequest('POST', '/orders', ['amount' => 800]);

        $client->request('GET', '/orders/by-vat/' . rawurlencode(strtolower(chunk_split($vatNumber, 4, ' '))));

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame($vatNumber, $body['vatNumber'] ?? null);
        self::assertSame([$created], $body['orders'] ?? null);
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
