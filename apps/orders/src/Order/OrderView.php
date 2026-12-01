<?php

declare(strict_types=1);

namespace App\Order;

use App\Entity\Buyer;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\PaymentInstrument;
use MSSTC4PHP\ValueObject\Documents\Name\GB\PersonName;

/**
 * The order as the API shows it: value objects in their canonical string form, a card, an IBAN and a Russian account only masked.
 *
 * @phpstan-type BuyerShape array{email: string|null, country: string|null, vatNumber: string|null, contactName: array{family: string, given: string|null, latin: string}|null}
 * @phpstan-type ItemShape array{gtin: string|null, isbn: string|null, quantity: int}
 * @phpstan-type PaymentShape array{method: 'bank_account'|'ru_bank_account'|'card', maskedIban: string|null, bic: string|null, maskedRuAccount: string|null, bik: string|null, maskedCard: string|null, reference: string|null}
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
            $buyer instanceof Buyer ? self::buyer($buyer) : null,
            array_map(self::item(...), $order->items()),
            $payment instanceof PaymentInstrument ? self::payment($payment, $order->paymentReference()?->value) : null,
        );
    }

    /**
     * The view for an unauthenticated read by id: the id is reachable from the public lookup by VAT number, so the
     * buyer's e-mail and name stay out.
     */
    public static function withoutContact(Order $order): self
    {
        $view = self::of($order);
        if ($view->buyer === null) {
            return $view;
        }

        return new self(
            $view->id,
            $view->status,
            $view->amount,
            $view->currency,
            ['email' => null, 'country' => $view->buyer['country'], 'vatNumber' => $view->buyer['vatNumber'], 'contactName' => null],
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

        return [
            'email' => $buyer->email?->value,
            'country' => $buyer->country?->value,
            'vatNumber' => $buyer->vatNumber?->value,
            'contactName' => $name instanceof PersonName ? [
                'family' => $name->family->value,
                'given' => $name->given?->value,
                'latin' => $name->latin()->value,
            ] : null,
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
        return [
            'method' => $payment->method(),
            'maskedIban' => $payment->maskedIban(),
            'bic' => $payment->bic?->value,
            'maskedRuAccount' => $payment->maskedRuAccount(),
            'bik' => $payment->bik?->value,
            'maskedCard' => $payment->maskedCard,
            'reference' => $reference,
        ];
    }
}
