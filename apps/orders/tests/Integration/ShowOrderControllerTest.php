<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ShowOrderControllerTest extends WebTestCase
{
    public function testShowsACreatedOrder(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', ['amount' => 700]);

        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/orders/' . $created['id']);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['id' => $created['id'], 'status' => 'pending', 'amount' => 700, 'currency' => 'EUR', 'buyer' => null, 'items' => [], 'payment' => null],
            json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testShowsTheStoredValueObjectsWithoutContactAndOnlyTheMaskedCard(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 700,
            'currency' => 'JPY',
            'buyer' => ['email' => 'buyer@example.com', 'country' => 'DE', 'contactName' => ['family' => 'Smith']],
            'items' => [['isbn' => '0-306-40615-2', 'quantity' => 3]],
            'payment' => ['cardNumber' => '5555-5555-5555-4444'],
        ]);
        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/orders/' . $created['id']);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('5555555555554444', $content);
        self::assertStringNotContainsString('buyer@example.com', $content);
        self::assertStringNotContainsString('Smith', $content);
        self::assertSame(
            [
                'id' => $created['id'],
                'status' => 'pending',
                'amount' => 700,
                'currency' => 'JPY',
                'buyer' => ['email' => null, 'country' => 'DE', 'vatNumber' => null, 'contactName' => null],
                'items' => [['gtin' => null, 'isbn' => '0306406152', 'quantity' => 3]],
                'payment' => ['method' => 'card', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => '555555******4444', 'reference' => null],
            ],
            json_decode($content, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    #[TestWith(['0190e0f6-0000-7000-8000-00000000ffff'])]
    #[TestWith(['not-a-uuid'])]
    public function testUnknownOrMalformedIdIsNotFound(string $id): void
    {
        $client = self::createClient();
        $client->request('GET', '/orders/' . $id);

        self::assertResponseStatusCodeSame(404);
    }
}
