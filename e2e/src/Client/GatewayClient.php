<?php

declare(strict_types=1);

namespace App\E2e\Client;

use JsonException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Webmozart\Assert\Assert;

/**
 * The optional value-object blocks of POST /orders, in their wire form.
 *
 * @phpstan-type OrderDetails array{
 *     currency?: non-empty-string,
 *     invoiceTypeCode?: string,
 *     buyer?: array{
 *         email?: string,
 *         country?: string,
 *         vatNumber?: string,
 *         contactName?: array{family: string, given?: string},
 *         address?: array{lines: list<string>, locality: string, postalCode?: string, dependentLocality?: string, administrativeArea?: string},
 *         electronicAddress?: string,
 *     },
 *     items?: list<array{gtin?: string, isbn?: string, quantity: int}>,
 *     payment?: array{iban: string, bic?: string}|array{cardNumber: string}|array{ruAccount: string, bik: string}|array{usdt: array{network: string, address: string}},
 * }
 */
final readonly class GatewayClient
{
    private HttpClientInterface $http;

    public function __construct(?string $baseUri = null)
    {
        $baseUri ??= getenv('GATEWAY_URL');
        Assert::stringNotEmpty($baseUri, 'GATEWAY_URL is not set.');
        $this->http = HttpClient::createForBaseUri($baseUri, ['timeout' => 10]);
    }

    /**
     * @param non-empty-string|null $idempotencyKey
     * @param array<string, string> $headers
     * @param OrderDetails $details
     */
    public function createOrder(int $amount, ?string $idempotencyKey = null, array $headers = [], array $details = []): GatewayResponse
    {
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->read($this->http->request('POST', '/orders', ['json' => ['amount' => $amount] + $details, 'headers' => $headers]));
    }

    /**
     * Passed as given (one encoded path segment): orders decides whether it is a VAT number.
     */
    public function ordersByVatNumber(string $vatNumber): GatewayResponse
    {
        return $this->read($this->http->request('GET', '/orders/by-vat/' . rawurlencode($vatNumber)));
    }

    /**
     * Requests are sent before any response is read, so HttpClient keeps them in flight together.
     *
     * @param positive-int $count
     * @param non-empty-string $idempotencyKey
     *
     * @return list<GatewayResponse>
     */
    public function createOrdersConcurrently(int $count, int $amount, string $idempotencyKey): array
    {
        $pending = [];
        for ($i = 0; $i < $count; $i++) {
            $pending[] = $this->http->request('POST', '/orders', [
                'json' => ['amount' => $amount],
                'headers' => ['Idempotency-Key' => $idempotencyKey],
            ]);
        }

        return array_map($this->read(...), $pending);
    }

    /**
     * @param non-empty-string $id
     * @param array<string, string> $headers
     */
    public function showOrder(string $id, array $headers = []): GatewayResponse
    {
        return $this->read($this->http->request('GET', '/orders/' . $id, ['headers' => $headers]));
    }

    /**
     * @param non-empty-string $path
     * @param array<string, string> $headers
     */
    public function get(string $path, array $headers = []): GatewayResponse
    {
        return $this->read($this->http->request('GET', $path, ['headers' => $headers]));
    }

    /**
     * @param array<string, string> $headers
     */
    public function probeBaggage(array $headers = []): GatewayResponse
    {
        return $this->read($this->http->request('GET', '/_probe/baggage', ['headers' => $headers]));
    }

    private function read(ResponseInterface $response): GatewayResponse
    {
        $content = $response->getContent(false);

        try {
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        $body = [];
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                $body[(string) $key] = $value;
            }
        }

        return new GatewayResponse($response->getStatusCode(), $body, $response->getHeaders(false), $content);
    }
}
