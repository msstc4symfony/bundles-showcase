<?php

declare(strict_types=1);

namespace App\E2e\Context;

use App\E2e\Client\GatewayClient;
use App\E2e\Client\GatewayResponse;
use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Hook\BeforeScenario;
use Behat\Step\Then;
use Behat\Step\When;
use Webmozart\Assert\Assert;

/**
 * The optional value-object blocks of an order (msstc4php vo-* packages), end to end through the gateway.
 *
 * @phpstan-import-type OrderDetails from GatewayClient
 */
final class ValueObjectContext implements Context
{
    private const string MASKED_IBAN = '******************3000';

    private OrderContext $orders;

    /** @var non-empty-string|null */
    private ?string $vatNumber = null;

    #[BeforeScenario]
    public function gatherContexts(BeforeScenarioScope $scope): void
    {
        $this->orders = OrderContext::from($scope);
    }

    #[When('I create an order for :amount :currency with a buyer, two items and a bank account')]
    public function iCreateAFullOrder(int $amount, string $currency): void
    {
        Assert::stringNotEmpty($currency);
        $this->vatNumber = $this->vatNumberOfThisRun();
        $this->create($amount, [
            'currency' => $currency,
            'buyer' => [
                'email' => 'buyer@example.com',
                'country' => 'DE',
                'vatNumber' => strtolower(chunk_split($this->vatNumber, 4, ' ')),
                'contactName' => ['family' => "O'Brien", 'given' => 'Siân'],
            ],
            'items' => [['gtin' => '4006381333931', 'quantity' => 2], ['isbn' => '978-0-306-40615-7', 'quantity' => 1]],
            'payment' => ['iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX'],
        ]);
    }

    #[When('I create an order for a buyer with VAT number :vatNumber')]
    public function iCreateAnOrderForABuyerWithVatNumber(string $vatNumber): void
    {
        $this->create(5000, ['buyer' => ['vatNumber' => $vatNumber]]);
    }

    #[When('I create an order for a buyer with a VAT number of this run')]
    public function iCreateAnOrderForABuyerWithAVatNumberOfThisRun(): void
    {
        $this->vatNumber = $this->vatNumberOfThisRun();
        $this->create(5000, ['buyer' => ['vatNumber' => $this->vatNumber]]);
    }

    #[When('I create an order for :amount paid by card :cardNumber')]
    public function iCreateAnOrderPaidByCard(int $amount, string $cardNumber): void
    {
        $this->create($amount, ['payment' => ['cardNumber' => $cardNumber]]);
    }

    #[When('I create an order for :amount paid by Russian account :account with BIK :bik')]
    public function iCreateAnOrderPaidByRussianAccount(int $amount, string $account, string $bik): void
    {
        $this->create($amount, ['currency' => 'RUB', 'payment' => ['ruAccount' => $account, 'bik' => $bik]]);
    }

    #[When('I create an order for a buyer in :country at :line in :postalCode :locality')]
    public function iCreateAnOrderForABuyerAt(string $country, string $line, string $postalCode, string $locality): void
    {
        $this->create(5000, ['buyer' => ['country' => $country, 'address' => ['lines' => [$line], 'locality' => $locality, 'postalCode' => $postalCode]]]);
    }

    #[When('I create an order for a buyer with electronic address :electronicAddress and invoice type code :code')]
    public function iCreateAnOrderWithAnElectronicAddress(string $electronicAddress, string $code): void
    {
        $this->create(5000, ['invoiceTypeCode' => $code, 'buyer' => ['electronicAddress' => $electronicAddress]]);
    }

    #[When('I create an order for :amount paid in USDT on :network to :address')]
    public function iCreateAnOrderPaidInUsdt(int $amount, string $network, string $address): void
    {
        $this->create($amount, ['currency' => 'USD', 'payment' => ['usdt' => ['network' => $network, 'address' => $address]]]);
    }

    #[When('I look up the orders of that VAT number')]
    public function iLookUpTheOrdersOfThatVatNumber(): void
    {
        Assert::notNull($this->vatNumber, 'No VAT number was used in this scenario.');
        $this->orders->scenario->lastResponse = $this->orders->gateway->ordersByVatNumber($this->vatNumber);
    }

    #[When('I look up the orders of VAT number :vatNumber')]
    public function iLookUpTheOrdersOfVatNumber(string $vatNumber): void
    {
        $this->orders->scenario->lastResponse = $this->orders->gateway->ordersByVatNumber($vatNumber);
    }

    #[Then('the response does not contain :text')]
    public function theResponseDoesNotContain(string $text): void
    {
        Assert::stringNotEmpty($text);
        Assert::notContains($this->orders->scenario->lastResponse()->content, $text);
    }

    #[Then('the violation is on :propertyPath')]
    public function theViolationIsOn(string $propertyPath): void
    {
        $violations = $this->orders->scenario->lastResponse()->body['violations'] ?? null;
        Assert::isList($violations);
        Assert::same(
            array_map(static fn (mixed $violation): mixed => \is_array($violation) ? $violation['propertyPath'] ?? null : null, $violations),
            [$propertyPath],
        );
    }

    #[Then('the order shows the buyer, the items and the bank account in canonical form')]
    public function theOrderShowsTheValueObjectsInCanonicalForm(): void
    {
        $body = $this->orders->scenario->lastResponse()->body;
        Assert::same($body['currency'] ?? null, 'PLN');
        Assert::same($body['buyer'] ?? null, [
            'email' => 'buyer@example.com',
            'country' => 'DE',
            'vatNumber' => $this->vatNumber,
            'contactName' => ['family' => "O'Brien", 'given' => 'Siân', 'latin' => 'OBRIEN<<SIAN'],
            'address' => null,
            'maskedAddress' => null,
            'electronicAddress' => null,
        ]);
        Assert::same($body['items'] ?? null, [
            ['gtin' => '4006381333931', 'isbn' => null, 'quantity' => 2],
            ['gtin' => null, 'isbn' => '9780306406157', 'quantity' => 1],
        ]);
        Assert::same($body['payment'] ?? null, ['method' => 'bank_account', 'maskedIban' => self::MASKED_IBAN, 'bic' => 'COBADEFFXXX', 'maskedRuAccount' => null, 'bik' => null, 'maskedCard' => null, 'usdt' => null, 'reference' => null]);
    }

    /**
     * billing issues an ISO 11649 reference (RF, two check digits, up to 21 characters) for an approved bank-account payment.
     */
    #[Then('the paid order carries a creditor reference')]
    public function thePaidOrderCarriesACreditorReference(): void
    {
        $payment = $this->order()->body['payment'] ?? null;
        Assert::isArray($payment);
        Assert::string($payment['reference'] ?? null);
        Assert::regex($payment['reference'], '/^RF\d{2}[0-9A-Z]{1,21}$/');
    }

    #[Then('the order shows the card as :masked')]
    public function theOrderShowsTheCardAs(string $masked): void
    {
        $payment = $this->order()->body['payment'] ?? null;
        Assert::isArray($payment);
        Assert::same($payment['method'] ?? null, 'card');
        Assert::same($payment['maskedCard'] ?? null, $masked);
    }

    #[Then('the order shows the Russian account as :masked with BIK :bik')]
    public function theOrderShowsTheRussianAccountAs(string $masked, string $bik): void
    {
        $payment = $this->order()->body['payment'] ?? null;
        Assert::isArray($payment);
        Assert::same($payment['method'] ?? null, 'ru_bank_account');
        Assert::same($payment['maskedRuAccount'] ?? null, $masked);
        Assert::same($payment['bik'] ?? null, $bik);
    }

    #[Then('the order shows the postal address with the line :line and the postal code :postalCode')]
    public function theOrderShowsThePostalAddress(string $line, string $postalCode): void
    {
        $buyer = $this->orders->scenario->lastResponse()->body['buyer'] ?? null;
        Assert::isArray($buyer);
        $address = $buyer['address'] ?? null;
        Assert::isArray($address);
        Assert::same($address['lines'] ?? null, [$line]);
        Assert::same($address['postalCode'] ?? null, $postalCode);
    }

    #[Then('looking the order up shows the postal address only as :masked')]
    public function lookingTheOrderUpShowsThePostalAddressOnlyAs(string $masked): void
    {
        $buyer = $this->order()->body['buyer'] ?? null;
        Assert::isArray($buyer);
        Assert::null($buyer['address'] ?? null);
        Assert::same($buyer['maskedAddress'] ?? null, $masked);
    }

    #[Then('the order shows the electronic address :electronicAddress and invoice type code :code')]
    public function theOrderShowsTheElectronicAddress(string $electronicAddress, string $code): void
    {
        $body = $this->orders->scenario->lastResponse()->body;
        $buyer = $body['buyer'] ?? null;
        Assert::isArray($buyer);
        Assert::same($buyer['electronicAddress'] ?? null, $electronicAddress);
        Assert::same($body['invoiceTypeCode'] ?? null, $code);
    }

    #[Then('looking the order up shows the electronic address as :electronicAddress')]
    public function lookingTheOrderUpShowsTheElectronicAddressAs(string $electronicAddress): void
    {
        $buyer = $this->order()->body['buyer'] ?? null;
        Assert::isArray($buyer);
        Assert::same($buyer['electronicAddress'] ?? null, $electronicAddress);
    }

    #[Then('the order shows the USDT payout on :network to :address')]
    public function theOrderShowsTheUsdtPayout(string $network, string $address): void
    {
        $payment = $this->order()->body['payment'] ?? null;
        Assert::isArray($payment);
        Assert::same($payment['method'] ?? null, 'usdt');
        Assert::same($payment['usdt'] ?? null, ['network' => $network, 'address' => $address]);
    }

    #[Then('looking the order up does not show :text')]
    public function lookingTheOrderUpDoesNotShow(string $text): void
    {
        Assert::stringNotEmpty($text);
        Assert::notContains($this->order()->content, $text);
    }

    #[Then('the orders found are the order I created')]
    public function theOrdersFoundAreTheOrderICreated(): void
    {
        $body = $this->orders->scenario->lastResponse()->body;
        Assert::same($body['vatNumber'] ?? null, $this->vatNumber);
        $found = $body['orders'] ?? null;
        Assert::isList($found);
        Assert::count($found, 1);
        Assert::isArray($found[0]);
        Assert::same($found[0]['id'] ?? null, $this->orders->scenario->lastOrderId());
    }

    private function order(): GatewayResponse
    {
        $response = $this->orders->gateway->showOrder($this->orders->scenario->lastOrderId());
        Assert::same($response->status, 200);

        return $response;
    }

    /**
     * @param OrderDetails $details
     */
    private function create(int $amount, array $details): void
    {
        $this->orders->recordCreation($this->orders->gateway->createOrder($amount, details: $details));
    }

    /**
     * A German VAT number (format only: DE and nine digits) that no earlier run used, so a lookup finds this order alone.
     *
     * @return non-empty-string
     */
    private function vatNumberOfThisRun(): string
    {
        return 'DE' . random_int(100_000_000, 999_999_999);
    }
}
