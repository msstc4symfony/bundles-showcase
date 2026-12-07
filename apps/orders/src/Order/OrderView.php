<?php

declare(strict_types=1);

namespace App\Order;

use App\Entity\Buyer;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\PaymentInstrument;
use App\Entity\UsdtNetwork;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;

/**
 * The order as the API shows it: value objects in their canonical string form, a card, an IBAN and a Russian account
 * only masked, a postal address in full only to the client that sent it.
 *
 * @phpstan-type AddressShape array{lines: non-empty-list<non-empty-string>, locality: non-empty-string, postalCode: string|null, dependentLocality: non-empty-string|null, administrativeArea: non-empty-string|null}
 * @phpstan-type BuyerShape array{email: string|null, country: string|null, vatNumber: string|null, contactName: array{family: string, given: string|null, latin: string}|null, address: AddressShape|null, maskedAddress: string|null, electronicAddress: string|null}
 * @phpstan-type ItemShape array{gtin: string|null, isbn: string|null, quantity: int}
 * @phpstan-type UsdtShape array{network: 'tron'|'ethereum', address: string}
 * @phpstan-type PaymentShape array{method: 'bank_account'|'ru_bank_account'|'card'|'usdt', maskedIban: string|null, bic: string|null, maskedRuAccount: string|null, bik: string|null, maskedCard: string|null, usdt: UsdtShape|null, reference: string|null}
 */
final readonly class OrderView
{
    /**
     * @param BuyerShape|null $buyer
     * @param list<ItemShape> $items
     * @param PaymentShape|null $payment
     */
    public function __construct(
        public string $id,
        public string $status,
        public int $amount,
        public string $currency,
        public string $invoiceTypeCode,
        public ?array $buyer,
        public array $items,
        public ?array $payment,
    ) {
    }

    public static function of(Order $order): self
    {
        $buyer = $order->buyer();
        $payment = $order->payment();

        return new self(
            $order->id(),
            $order->status()->value,
            $order->amount(),
            $order->currency()->value,
            $order->invoiceTypeCode()->value,
            $buyer instanceof Buyer ? self::buyer($buyer) : null,
            array_map(self::item(...), $order->items()),
            $payment instanceof PaymentInstrument ? self::payment($payment, $order->paymentReference()?->value) : null,
        );
    }

    /**
     * The view for an unauthenticated read by id: the id is reachable from the public lookup by VAT number, so the
     * buyer's e-mail, name and postal address stay out (the address only masked), and the electronic address shows its
     * scheme only.
     */
    public static function withoutContact(Order $order): self
    {
        $view = self::of($order);
        $buyer = $order->buyer();
        if ($view->buyer === null || !$buyer instanceof Buyer) {
            return $view;
        }

        return new self(
            $view->id,
            $view->status,
            $view->amount,
            $view->currency,
            $view->invoiceTypeCode,
            [
                'email' => null,
                'country' => $view->buyer['country'],
                'vatNumber' => $view->buyer['vatNumber'],
                'contactName' => null,
                'address' => null,
                'maskedAddress' => $view->buyer['maskedAddress'],
                'electronicAddress' => $buyer->maskedElectronicAddress(),
            ],
            $view->items,
            $view->payment,
        );
    }

    /**
     * @return BuyerShape
     */
    private static function buyer(Buyer $buyer): array
    {
        $name = $buyer->contactName;
        $address = $buyer->address;

        return [
            'email' => $buyer->email?->value,
            'country' => $buyer->country?->value,
            'vatNumber' => $buyer->vatNumber?->value,
            'contactName' => $name instanceof PersonName ? [
                'family' => $name->family->value,
                'given' => $name->given?->value,
                'latin' => $name->latin()->value,
            ] : null,
            'address' => $address instanceof PostalAddress ? self::address($address) : null,
            'maskedAddress' => $address?->masked(),
            'electronicAddress' => $buyer->electronicAddress?->value,
        ];
    }

    /**
     * The request shape, the country being the buyer's; the postal code in its national canonical form.
     *
     * @return AddressShape
     */
    private static function address(PostalAddress $address): array
    {
        return [
            'lines' => $address->addressLines,
            'locality' => $address->locality,
            'postalCode' => $address->postalCode?->code(),
            'dependentLocality' => $address->dependentLocality,
            'administrativeArea' => $address->administrativeArea,
        ];
    }

    /**
     * @return ItemShape
     */
    private static function item(OrderItem $item): array
    {
        return ['gtin' => $item->gtin()?->value, 'isbn' => $item->isbn()?->value, 'quantity' => $item->quantity()];
    }

    /**
     * @return PaymentShape
     */
    private static function payment(PaymentInstrument $payment, ?string $reference): array
    {
        $network = $payment->usdtNetwork();
        $wallet = $payment->usdtAddress();

        return [
            'method' => $payment->method(),
            'maskedIban' => $payment->maskedIban(),
            'bic' => $payment->bic?->value,
            'maskedRuAccount' => $payment->maskedRuAccount(),
            'bik' => $payment->bik?->value,
            'maskedCard' => $payment->maskedCard,
            'usdt' => $network instanceof UsdtNetwork && $wallet !== null ? ['network' => $network->value, 'address' => $wallet->value] : null,
            'reference' => $reference,
        ];
    }
}
