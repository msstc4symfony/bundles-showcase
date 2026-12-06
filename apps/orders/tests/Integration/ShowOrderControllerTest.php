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
            ['id' => $created['id'], 'status' => 'pending', 'amount' => 700, 'currency' => 'EUR', 'invoiceTypeCode' => '380', 'buyer' => null, 'items' => [], 'payment' => null],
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
                'invoiceTypeCode' => '380',
                'buyer' => ['email' => null, 'country' => 'DE', 'vatNumber' => null, 'contactName' => null, 'address' => null, 'maskedAddress' => null, 'electronicAddress' => null],
                'items' => [['gtin' => null, 'isbn' => '0306406152', 'quantity' => 3]],
                'payment' => ['method' => 'card', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => '555555******4444', 'usdt' => null, 'reference' => null],
            ],
            json_decode($content, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testShowsThePostalAddressOnlyMaskedAndHidesAnEmailElectronicAddress(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 700,
            'buyer' => [
                'country' => 'DE',
                'address' => ['lines' => ['Musterstraße 1', 'Hinterhaus'], 'locality' => 'Musterstadt', 'postalCode' => '12345'],
                'electronicAddress' => 'EM:buyer@example.com',
            ],
        ]);
        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/orders/' . $created['id']);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        foreach (['Musterstra', 'Hinterhaus', '12345', 'buyer@example.com'] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }

        $body = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(
            ['email' => null, 'country' => 'DE', 'vatNumber' => null, 'contactName' => null, 'address' => null, 'maskedAddress' => '***, Musterstadt, 12***, DE', 'electronicAddress' => 'EM:***'],
            $body['buyer'] ?? null,
        );
    }

    public function testShowsABusinessElectronicAddressAndTheUsdtAddressInFull(): void
    {
        $client = self::createClient();
        $client->jsonRequest('POST', '/orders', [
            'amount' => 700,
            'invoiceTypeCode' => '381',
            'buyer' => ['electronicAddress' => '0088:4000001000005'],
            'payment' => ['usdt' => ['network' => 'ethereum', 'address' => '0x0123456789abcdef0123456789abcdef01234567']],
        ]);
        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsString($created['id'] ?? null);

        $client->request('GET', '/orders/' . $created['id']);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('381', $body['invoiceTypeCode'] ?? null);
        self::assertIsArray($body['buyer'] ?? null);
        self::assertSame('0088:4000001000005', $body['buyer']['electronicAddress'] ?? null);
        self::assertSame(
            ['method' => 'usdt', 'maskedIban' => null, 'bic' => null, 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => null, 'usdt' => ['network' => 'ethereum', 'address' => '0x0123456789abcDEF0123456789abCDef01234567'], 'reference' => null],
            $body['payment'] ?? null,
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
