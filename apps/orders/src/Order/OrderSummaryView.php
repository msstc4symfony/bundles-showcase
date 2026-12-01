<?php

declare(strict_types=1);

namespace App\Order;

use App\Entity\Order;
use DateTimeInterface;

/**
 * An order as a lookup by VAT number shows it. A VAT number is public, so the answer carries nothing about the
 * buyer's person or bank: no e-mail, name, IBAN or items.
 */
final readonly class OrderSummaryView
{
    public function __construct(
        public string $id,
        public string $status,
        public int $amount,
        public string $currency,
        public string $createdAt,
    ) {
    }

    public static function of(Order $order): self
    {
        return new self(
            $order->id(),
            $order->status()->value,
            $order->amount(),
            $order->currency()->value,
            $order->createdAt()->format(DateTimeInterface::ATOM),
        );
    }
}
